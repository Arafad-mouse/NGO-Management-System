<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\JournalEntry;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Services\AccountingProvisioningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Throwable;

class OrganizationController extends Controller
{
    public function synchronize(Request $request): JsonResponse
    {
        $claims = $request->attributes->get('clerk_claims');
        abort_unless(
            is_string($claims?->org_id ?? null) && ($claims->org_role ?? null) === 'org:admin',
            403
        );

        $validated = $request->validate(['name' => 'required|string|max:150']);
        $user = $request->user();

        /** @var array{organization: Organization, created: bool} $result */
        $result = DB::transaction(function () use ($claims, $validated, $user): array {
            $organization = Organization::firstOrCreate(
                ['clerk_organization_id' => $claims->org_id],
                ['name' => $validated['name'], 'primary_currency' => 'SLSH']
            );
            $created = $organization->wasRecentlyCreated;
            $organization = Organization::whereKey($organization->id)->lockForUpdate()->firstOrFail();
            abort_unless($organization->status === 'active', 403);

            if (! $created && $organization->memberships()->exists()) {
                $activeMembership = OrganizationMembership::where('organization_id', $organization->id)
                    ->where('user_id', $user->id)
                    ->where('status', 'active')
                    ->exists();
                abort_unless($activeMembership, 403);
            }

            $membership = OrganizationMembership::where('organization_id', $organization->id)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();
            $hasActiveOwner = OrganizationMembership::where('organization_id', $organization->id)
                ->where('status', 'active')
                ->where('application_role', 'owner')
                ->exists();

            OrganizationMembership::updateOrCreate(
                ['organization_id' => $organization->id, 'user_id' => $user->id],
                [
                    'clerk_role' => 'org:admin',
                    'application_role' => $membership?->application_role === 'owner' || ! $hasActiveOwner
                        ? 'owner'
                        : 'admin',
                    'status' => 'active',
                    'joined_at' => $membership?->joined_at ?? now(),
                ]
            );

            return ['organization' => $organization, 'created' => $created];
        });

        try {
            app(AccountingProvisioningService::class)->provision($result['organization']);
        } catch (Throwable $exception) {
            Organization::whereKey($result['organization']->id)
                ->update(['accounting_status' => 'failed']);

            report($exception);

            return response()->json([
                'success' => false,
                'code' => 'ACCOUNTING_PROVISIONING_FAILED',
            ], 503);
        }

        $result['organization']->refresh();

        return response()->json(
            ['success' => true, 'data' => $result['organization']],
            $result['created'] ? 201 : 200
        );
    }

    public function show(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $request->attributes->get('organization')]);
    }

    public function update(Request $request): JsonResponse
    {
        abort_unless(in_array($request->user()->role, ['admin', 'owner'], true), 403);

        $organization = $request->attributes->get('organization');
        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:150',
            'legal_name' => 'nullable|string|max:150',
            'organization_type' => 'nullable|string|max:60',
            'country' => 'nullable|string|size:2',
            'primary_currency' => ['sometimes', 'required', 'string', 'max:5', Rule::exists('currencies', 'code')],
            'timezone' => 'nullable|string|max:64',
            'preferred_language' => 'sometimes|required|string|max:8',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'registration_number' => 'nullable|string|max:100',
            'address' => 'nullable|string',
        ]);
        if (
            isset($validated['primary_currency'])
            && $validated['primary_currency'] !== $organization->primary_currency
            && JournalEntry::where('organization_id', $organization->id)->exists()
        ) {
            return response()->json([
                'success' => false,
                'code' => 'FUNCTIONAL_CURRENCY_LOCKED',
            ], 422);
        }

        $organization->fill($validated);
        $organization->save();

        return response()->json(['success' => true, 'data' => $organization]);
    }

    public function updateGuaranteePolicy(Request $request): JsonResponse
    {
        abort_unless(in_array($request->user()->role, ['admin', 'owner'], true), 403);

        $validated = $request->validate([
            'limits' => ['required', 'array', 'min:1', 'max:20'],
            'limits.*' => ['required', 'numeric', 'gt:0', 'max:9999999999999.99'],
        ]);
        foreach (array_keys($validated['limits']) as $currencyCode) {
            abort_unless(
                is_string($currencyCode)
                    && preg_match('/^[A-Z]{3,5}$/', $currencyCode) === 1
                    && DB::table('currencies')->where('code', $currencyCode)->exists(),
                422,
                'Each exposure limit must use a supported currency code.'
            );
        }

        $organization = $request->attributes->get('organization');
        $supportedCurrencies = array_map('strtoupper', array_filter(array_merge(
            $organization->supported_currencies ?? [],
            [$organization->primary_currency]
        )));
        if ($supportedCurrencies !== []) {
            abort_if(array_diff(array_keys($validated['limits']), $supportedCurrencies) !== [], 422, 'A guarantee limit uses a currency not enabled for this organization.');
        }

        $settings = $organization->settings ?? [];
        $settings['guarantee_exposure_limits'] = $validated['limits'];
        $organization->settings = $settings;
        $organization->save();

        return response()->json([
            'success' => true,
            'data' => ['limits' => $organization->settings['guarantee_exposure_limits']],
        ]);
    }

    public function updateCollateralPolicy(Request $request): JsonResponse
    {
        abort_unless(in_array($request->user()->role, ['admin', 'owner'], true), 403);

        $validated = $request->validate([
            'max_ltv_percent' => ['required', 'numeric', 'gt:0', 'lte:100'],
        ]);

        $organization = $request->attributes->get('organization');
        $settings = $organization->settings ?? [];
        $settings['collateral_policy'] = ['max_ltv_percent' => (string) $validated['max_ltv_percent']];
        $organization->settings = $settings;
        $organization->save();

        return response()->json([
            'success' => true,
            'data' => ['maxLtvPercent' => $settings['collateral_policy']['max_ltv_percent']],
        ]);
    }

    public function updateFinancingPolicy(Request $request): JsonResponse
    {
        abort_unless(in_array($request->user()->role, ['admin', 'owner'], true), 403);

        $validated = $request->validate([
            'allow_unverified_kyc' => ['sometimes', 'boolean'],
            'products' => ['sometimes', 'array'],
            'products.*' => ['array'],
            'products.*.enabled' => ['sometimes', 'boolean'],
            'products.*.min_amount' => ['nullable', 'numeric', 'min:0'],
            'products.*.max_amount' => ['nullable', 'numeric', 'min:0'],
            'products.*.customer_types' => ['nullable', 'array'],
            'products.*.customer_types.*' => ['string', Rule::in(['individual', 'business'])],
            'products.*.required_documents' => ['nullable', 'array'],
            'products.*.requires_guarantor' => ['sometimes', 'boolean'],
            'products.*.requires_collateral' => ['sometimes', 'boolean'],
            'products.*.required_documents.*' => ['string', Rule::in([
                'identification', 'business_registration', 'supplier_quotation',
                'asset_specification', 'business_plan', 'financial_statement',
                'agreement', 'supporting',
            ])],
        ]);
        foreach (['murabaha', 'ijara', 'musharaka'] as $product) {
            if (isset($validated['products'][$product])) {
                abort_unless(
                    ! isset($validated['products'][$product]['min_amount'], $validated['products'][$product]['max_amount'])
                        || (float) $validated['products'][$product]['min_amount'] <= (float) $validated['products'][$product]['max_amount'],
                    422,
                    'The minimum amount cannot exceed the maximum amount.'
                );
            }
        }

        $organization = $request->attributes->get('organization');
        $settings = $organization->settings ?? [];
        $existing = $settings['financing_products'] ?? [];
        $settings['financing_products'] = [
            'allow_unverified_kyc' => $validated['allow_unverified_kyc'] ?? ($existing['allow_unverified_kyc'] ?? false),
            'products' => array_merge($existing['products'] ?? [], $validated['products'] ?? []),
        ];
        $organization->settings = $settings;
        $organization->save();

        return response()->json([
            'success' => true,
            'data' => $settings['financing_products'],
        ]);
    }
}
