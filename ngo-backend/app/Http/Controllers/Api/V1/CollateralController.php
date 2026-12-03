<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\CollateralResource;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\CollateralAsset;
use App\Models\CollateralDocument;
use App\Models\CollateralPledge;
use App\Models\CollateralValuation;
use App\Models\Customer;
use App\Models\FinancingContract;
use App\Models\Loan;
use App\Models\Organization;
use App\Services\AuditLogger;
use App\Support\OrganizationContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class CollateralController extends Controller
{
    private const EDITABLE_STATUSES = ['draft', 'under_review'];

    private const DOCUMENT_STATUSES = ['draft', 'under_review', 'pending_verification', 'available'];

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'branch_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in([
                'draft', 'pending_verification', 'available', 'pledged',
                'under_review', 'released', 'rejected',
            ])],
            'category' => ['nullable', Rule::in(['vehicle', 'real_estate', 'machinery', 'valuable', 'other'])],
            'lien_status' => ['sometimes', Rule::in(['none', 'disclosed', 'discharged'])],
            'customer_id' => ['nullable', 'integer'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = CollateralAsset::query()
            ->with('customer')
            ->withCount(['pledges as active_pledges_count' => fn (Builder $query) => $query->where('status', 'pledged')])
            ->latest('id');
        $this->applyBranchScope($query, $request);

        if (! empty($validated['branch_id'])) {
            $this->assertBranchAccess($request, (int) $validated['branch_id']);
            $query->where('branch_id', $validated['branch_id']);
        }
        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['category'])) {
            $query->where('category', $validated['category']);
        }
        if (! empty($validated['customer_id'])) {
            $query->where('customer_id', $validated['customer_id']);
        }
        if (! empty($validated['date_from'])) {
            $query->whereDate('created_at', '>=', $validated['date_from']);
        }
        if (! empty($validated['date_to'])) {
            $query->whereDate('created_at', '<=', $validated['date_to']);
        }
        if (! empty($validated['search'])) {
            $term = $validated['search'];
            $query->where(fn (Builder $builder) => $builder
                ->where('name', 'like', "%{$term}%")
                ->orWhere('reference', 'like', "%{$term}%")
                ->orWhere('owner_name', 'like', "%{$term}%")
                ->orWhereHas('customer', fn (Builder $customer) => $customer
                    ->where('name', 'like', "%{$term}%")
                    ->orWhere('customer_code', 'like', "%{$term}%")));
        }

        $paginator = $query->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'success' => true,
            'data' => CollateralResource::collection($paginator->getCollection())->resolve($request),
            'meta' => [
                'currentPage' => $paginator->currentPage(),
                'lastPage' => $paginator->lastPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function summary(Request $request): JsonResponse
    {
        $query = CollateralAsset::query();
        $this->applyBranchScope($query, $request);
        $assets = clone $query;
        $pledges = CollateralPledge::query();
        $this->applyPledgeBranchScope($pledges, $request);

        $valueByCurrency = (clone $assets)
            ->whereIn('status', ['available', 'pledged'])
            ->select('currency_code')
            ->selectRaw('SUM(COALESCE(assessed_value, estimated_value)) as amount')
            ->groupBy('currency_code')
            ->get()
            ->map(fn (CollateralAsset $row) => [
                'currencyCode' => $row->currency_code,
                'amount' => (string) $row->amount,
            ])->values();

        $organization = Organization::find(app(OrganizationContext::class)->id());
        $ltvLimit = $organization?->settings['collateral_policy']['max_ltv_percent'] ?? null;

        return response()->json([
            'success' => true,
            'data' => [
                'totalAssets' => (clone $assets)->count(),
                'pendingVerification' => (clone $assets)->where('status', 'pending_verification')->count(),
                'availableAssets' => (clone $assets)->where('status', 'available')->count(),
                'pledgedAssets' => (clone $assets)->where('status', 'pledged')->count(),
                'releasedAssets' => (clone $assets)->where('status', 'released')->count(),
                'rejectedAssets' => (clone $assets)->where('status', 'rejected')->count(),
                'totalValueByCurrency' => $valueByCurrency,
                'activePledges' => (clone $pledges)->where('status', 'pledged')->count(),
                'ltvPolicyConfigured' => is_numeric($ltvLimit),
                'maxLtvPercent' => is_numeric($ltvLimit) ? (string) $ltvLimit : null,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->assetRules());
        $this->assertBranchAccess($request, (int) $validated['branch_id']);
        $this->assertCustomerBranch($validated['customer_id'], (int) $validated['branch_id']);
        $this->assertCurrencySupported((int) app(OrganizationContext::class)->id(), $validated['currency_code']);

        $asset = DB::transaction(function () use ($validated, $request): CollateralAsset {
            $asset = CollateralAsset::create([
                'branch_id' => $validated['branch_id'],
                'customer_id' => $validated['customer_id'],
                'reference' => 'COL-'.Str::upper(Str::random(10)),
                'category' => $validated['category'],
                'name' => $validated['name'],
                'owner_name' => $validated['owner_name'] ?? null,
                'estimated_value' => $validated['estimated_value'] ?? null,
                'currency_code' => $validated['currency_code'],
                'attributes' => $validated['attributes'] ?? null,
                'status' => 'draft',
                'created_by' => $request->user()->id,
            ]);
            AuditLogger::record($request->user(), 'collateral.draft_created', $asset, null, [
                'reference' => $asset->reference,
                'category' => $asset->category,
                'branch_id' => $asset->branch_id,
            ]);

            return $asset;
        });

        return response()->json([
            'success' => true,
            'data' => CollateralResource::make($this->loadAsset($asset))->resolve($request),
        ], Response::HTTP_CREATED);
    }

    public function show(Request $request, CollateralAsset $collateral): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $collateral->branch_id);

        return response()->json([
            'success' => true,
            'data' => CollateralResource::make($this->loadAsset($collateral, true))->resolve($request),
        ]);
    }

    public function update(Request $request, CollateralAsset $collateral): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $collateral->branch_id);
        abort_unless(in_array($collateral->status, self::EDITABLE_STATUSES, true), 409, 'Only a draft or returned asset can be edited.');

        $validated = $request->validate($this->assetRules(false));
        $branchId = (int) ($validated['branch_id'] ?? $collateral->branch_id);
        $this->assertBranchAccess($request, $branchId);
        if (isset($validated['customer_id'])) {
            $this->assertCustomerBranch((int) $validated['customer_id'], $branchId);
        }
        if (isset($validated['currency_code'])) {
            $this->assertCurrencySupported((int) app(OrganizationContext::class)->id(), $validated['currency_code']);
        }

        DB::transaction(function () use ($collateral, $validated, $request): void {
            $old = ['status' => $collateral->status];
            $collateral->update([
                'branch_id' => $validated['branch_id'] ?? $collateral->branch_id,
                'customer_id' => $validated['customer_id'] ?? $collateral->customer_id,
                'category' => $validated['category'] ?? $collateral->category,
                'name' => $validated['name'] ?? $collateral->name,
                'owner_name' => $validated['owner_name'] ?? $collateral->owner_name,
                'estimated_value' => $validated['estimated_value'] ?? $collateral->estimated_value,
                'currency_code' => $validated['currency_code'] ?? $collateral->currency_code,
                'attributes' => $validated['attributes'] ?? $collateral->attributes,
            ]);
            AuditLogger::record($request->user(), 'collateral.draft_updated', $collateral, $old, [
                'branch_id' => $collateral->branch_id,
            ]);
        });

        return response()->json([
            'success' => true,
            'data' => CollateralResource::make($this->loadAsset($collateral->refresh(), true))->resolve($request),
        ]);
    }

    public function submit(Request $request, CollateralAsset $collateral): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $collateral->branch_id);
        abort_unless(in_array($collateral->status, self::EDITABLE_STATUSES, true), 409, 'This asset cannot be submitted for verification.');
        abort_unless(
            $collateral->estimated_value !== null && bccomp((string) $collateral->estimated_value, '0', 2) === 1,
            422,
            'An estimated value is required before verification.'
        );
        abort_unless(
            $collateral->documents()->exists(),
            422,
            'At least one ownership or supporting document is required before verification.'
        );

        DB::transaction(function () use ($collateral, $request): void {
            $collateral->update([
                'status' => 'pending_verification',
                'submitted_by' => $request->user()->id,
                'submitted_at' => now(),
                'reviewed_by' => null,
                'reviewed_at' => null,
                'review_notes' => null,
            ]);
            AuditLogger::record($request->user(), 'collateral.submitted', $collateral, null, [
                'reference' => $collateral->reference,
                'status' => $collateral->status,
            ]);
        });

        return response()->json([
            'success' => true,
            'data' => CollateralResource::make($this->loadAsset($collateral->refresh(), true))->resolve($request),
        ]);
    }

    public function review(Request $request, CollateralAsset $collateral): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $collateral->branch_id);
        abort_unless($collateral->status === 'pending_verification', 409, 'The asset is not awaiting verification.');
        abort_unless((int) $collateral->submitted_by !== (int) $request->user()->id, 403, 'The submitting user cannot verify their own asset.');
        $validated = $request->validate([
            'status' => ['required', Rule::in(['available', 'rejected', 'under_review'])],
            'review_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($collateral, $validated, $request): void {
            $old = ['status' => $collateral->status];
            $collateral->update([
                'status' => $validated['status'],
                'review_notes' => $validated['review_notes'] ?? null,
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ]);
            AuditLogger::record($request->user(), 'collateral.reviewed', $collateral, $old, [
                'status' => $collateral->status,
                'review_notes' => $collateral->review_notes,
            ]);
        });

        return response()->json([
            'success' => true,
            'data' => CollateralResource::make($this->loadAsset($collateral->refresh(), true))->resolve($request),
        ]);
    }

    public function storeValuation(Request $request, CollateralAsset $collateral): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $collateral->branch_id);
        abort_unless(
            in_array($collateral->status, ['draft', 'under_review', 'pending_verification', 'available'], true),
            409,
            'Valuations cannot be added to a pledged, released or rejected asset.'
        );
        $validated = $request->validate([
            'currency_code' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
            'estimated_value' => ['nullable', 'numeric', 'min:0', 'max:9999999999999.99'],
            'market_value' => ['nullable', 'numeric', 'min:0', 'max:9999999999999.99'],
            'assessed_value' => ['required', 'numeric', 'gt:0', 'max:9999999999999.99'],
            'valuation_date' => ['required', 'date', 'before_or_equal:today'],
            'valuator_name' => ['nullable', 'string', 'max:150'],
            'valuator_reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        abort_if(
            $validated['currency_code'] !== $collateral->currency_code,
            422,
            'The valuation currency must match the asset currency.'
        );

        $valuation = DB::transaction(function () use ($collateral, $validated, $request): CollateralValuation {
            $version = ((int) $collateral->valuations()->max('version')) + 1;
            $valuation = CollateralValuation::create([
                'branch_id' => $collateral->branch_id,
                'collateral_asset_id' => $collateral->id,
                'version' => $version,
                'currency_code' => $validated['currency_code'],
                'estimated_value' => $validated['estimated_value'] ?? null,
                'market_value' => $validated['market_value'] ?? null,
                'assessed_value' => $validated['assessed_value'],
                'valuation_date' => $validated['valuation_date'],
                'valuator_name' => $validated['valuator_name'] ?? null,
                'valuator_reference' => $validated['valuator_reference'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'status' => 'pending_review',
                'submitted_by' => $request->user()->id,
            ]);
            AuditLogger::record($request->user(), 'collateral.valuation_submitted', $valuation, null, [
                'collateral_asset_id' => $collateral->id,
                'version' => $version,
                'assessed_value' => (string) $valuation->assessed_value,
            ]);

            return $valuation;
        });

        return response()->json(['success' => true, 'data' => [
            'id' => (string) $valuation->id,
            'version' => $valuation->version,
            'status' => $valuation->status,
        ]], Response::HTTP_CREATED);
    }

    public function reviewValuation(Request $request, CollateralAsset $collateral, CollateralValuation $valuation): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $collateral->branch_id);
        abort_unless((int) $valuation->collateral_asset_id === (int) $collateral->id, 404);
        abort_unless($valuation->status === 'pending_review', 409, 'This valuation is not awaiting review.');
        abort_unless((int) $valuation->submitted_by !== (int) $request->user()->id, 403, 'The submitting user cannot review their own valuation.');
        $validated = $request->validate([
            'status' => ['required', Rule::in(['verified', 'rejected'])],
            'review_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($collateral, $valuation, $validated, $request): void {
            $old = ['status' => $valuation->status];
            if ($validated['status'] === 'verified') {
                $collateral->valuations()->where('status', 'verified')->update(['status' => 'superseded']);
            }
            $valuation->update([
                'status' => $validated['status'],
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
                'review_notes' => $validated['review_notes'] ?? null,
            ]);
            if ($validated['status'] === 'verified') {
                $collateral->update(['assessed_value' => $valuation->assessed_value]);
            }
            AuditLogger::record($request->user(), 'collateral.valuation_reviewed', $valuation, $old, [
                'status' => $valuation->status,
                'version' => $valuation->version,
            ]);
        });

        return response()->json(['success' => true, 'data' => [
            'id' => (string) $valuation->id,
            'status' => $valuation->status,
            'reviewedAt' => $valuation->reviewed_at?->toIso8601String(),
        ]]);
    }

    public function uploadDocument(Request $request, CollateralAsset $collateral): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $collateral->branch_id);
        abort_unless(in_array($collateral->status, self::DOCUMENT_STATUSES, true), 409, 'Documents cannot be added to this asset.');
        $validated = $request->validate([
            'document_type' => ['required', Rule::in([
                'ownership_certificate', 'registration', 'asset_photo', 'valuation_report',
                'inspection_report', 'insurance', 'pledge_agreement', 'release_certificate', 'supporting',
            ])],
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
        ]);

        $file = $validated['file'];
        $contents = file_get_contents($file->getRealPath());
        abort_if($contents === false, 422, 'The uploaded document could not be read.');
        $diskName = (string) config('filesystems.kyc_disk', 'local');
        $path = 'collateral/'.$collateral->organization_id.'/'.$collateral->id.'/'.Str::uuid().'.enc';
        abort_unless(Storage::disk($diskName)->put($path, Crypt::encryptString($contents)), 500, 'The encrypted document could not be stored.');

        try {
            $document = CollateralDocument::create([
                'branch_id' => $collateral->branch_id,
                'collateral_asset_id' => $collateral->id,
                'uploaded_by' => $request->user()->id,
                'document_type' => $validated['document_type'],
                'original_name' => basename($file->getClientOriginalName()),
                'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                'file_size' => $file->getSize(),
                'storage_disk' => $diskName,
                'storage_path' => $path,
            ]);
        } catch (\Throwable $exception) {
            Storage::disk($diskName)->delete($path);
            throw $exception;
        }

        AuditLogger::record($request->user(), 'collateral.document_uploaded', $document, null, [
            'collateral_asset_id' => $collateral->id,
            'document_type' => $document->document_type,
        ]);

        return response()->json([
            'success' => true,
            'data' => CollateralResource::make($this->loadAsset($collateral->fresh(), true))->resolve($request),
        ], Response::HTTP_CREATED);
    }

    public function downloadDocument(Request $request, CollateralAsset $collateral, CollateralDocument $document): Response
    {
        $this->assertBranchAccess($request, (int) $collateral->branch_id);
        abort_unless((int) $document->collateral_asset_id === (int) $collateral->id, 404);
        $ciphertext = Storage::disk($document->storage_disk)->get($document->storage_path);
        abort_unless(is_string($ciphertext), 404, 'Document not found.');
        $contents = Crypt::decryptString($ciphertext);

        AuditLogger::record($request->user(), 'collateral.document_accessed', $document, null, [
            'collateral_asset_id' => $collateral->id,
            'document_type' => $document->document_type,
        ]);

        return response($contents, 200, [
            'Content-Type' => $document->mime_type,
            'Content-Disposition' => 'inline; filename="'.str_replace('"', '', $document->original_name).'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function pledge(Request $request, CollateralAsset $collateral): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $collateral->branch_id);
        $validated = $request->validate([
            'loan_id' => ['required_without:financing_contract_id', 'nullable', 'integer'],
            'financing_contract_id' => ['required_without:loan_id', 'nullable', 'integer'],
            'pledged_at' => ['nullable', 'date'],
        ]);

        $pledge = DB::transaction(function () use ($collateral, $validated, $request): CollateralPledge {
            $locked = CollateralAsset::whereKey($collateral->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'available', 409, 'Only an available asset can be pledged.');
            abort_unless(
                $locked->assessed_value !== null && bccomp((string) $locked->assessed_value, '0', 2) === 1,
                422,
                'A verified valuation is required before pledging.'
            );
            abort_if(
                $locked->pledges()->where('status', 'pledged')->exists(),
                409,
                'This asset already secures an active financing contract.'
            );

            // A pledge may secure an active legacy loan or a pre-release
            // financing contract — the asset is locked before cash moves.
            $financingContract = null;
            if (! empty($validated['financing_contract_id'])) {
                $financingContract = FinancingContract::whereKey($validated['financing_contract_id'])->lockForUpdate()->firstOrFail();
                abort_unless(in_array($financingContract->status, ['pending_disbursement', 'purchased', 'ownership_verified', 'active'], true), 422, 'The financing contract is not eligible for collateral.');
                abort_unless((int) $financingContract->organization_id === (int) $locked->organization_id, 422, 'The financing contract belongs to another organization.');
                $loan = null;
                $contractBranchId = (int) $financingContract->branch_id;
                $contractCustomerId = (int) $financingContract->customer_id;
                $financingAmount = (string) $financingContract->total_payable_amount;
                $contractType = 'financing_contract';
                $contractRef = $financingContract->reference;
            } else {
                $loan = Loan::whereKey($validated['loan_id'])->lockForUpdate()->firstOrFail();
                abort_unless(in_array($loan->status, ['active', 'overdue'], true), 422, 'The financing contract is not eligible for collateral.');
                $contractBranchId = (int) $loan->branch_id;
                $contractCustomerId = (int) $loan->customer_id;
                $financingAmount = (string) $loan->cached_outstanding;
                $contractType = 'legacy_mfi_loan';
                $contractRef = (string) $loan->id;
            }
            abort_unless($contractBranchId === (int) $locked->branch_id, 422, 'The asset and financing contract must belong to the same branch.');
            abort_unless($contractCustomerId === (int) $locked->customer_id, 422, 'The asset owner must match the financing customer.');

            $collateralValue = (string) $locked->assessed_value;
            $ltv = bccomp($collateralValue, '0', 2) === 1
                ? bcdiv(bcmul($financingAmount, '100', 6), $collateralValue, 2)
                : null;

            $organization = Organization::find(app(OrganizationContext::class)->id());
            $maxLtv = $organization?->settings['collateral_policy']['max_ltv_percent'] ?? null;
            if (is_numeric($maxLtv) && $ltv !== null) {
                abort_if(bccomp($ltv, (string) $maxLtv, 2) === 1, 422, 'The pledge exceeds the configured loan-to-value limit.');
            }

            $pledge = CollateralPledge::create([
                'branch_id' => $locked->branch_id,
                'collateral_asset_id' => $locked->id,
                'customer_id' => $locked->customer_id,
                'loan_id' => $loan?->id,
                'contract_type' => $contractType,
                'contract_id' => $contractRef,
                'financing_amount' => $financingAmount,
                'collateral_value' => $collateralValue,
                'ltv_percent' => $ltv,
                'currency_code' => $locked->currency_code,
                'pledged_at' => $validated['pledged_at'] ?? now()->toDateString(),
                'status' => 'pledged',
                'pledged_by' => $request->user()->id,
            ]);
            $locked->update(['status' => 'pledged']);
            AuditLogger::record($request->user(), 'collateral.pledged', $pledge, null, [
                'collateral_asset_id' => $locked->id,
                'loan_id' => $loan->id,
                'ltv_percent' => $ltv,
            ]);

            return $pledge;
        });

        return response()->json([
            'success' => true,
            'data' => CollateralResource::make($this->loadAsset($collateral->refresh(), true))->resolve($request),
        ], Response::HTTP_CREATED);
    }

    public function release(Request $request, CollateralAsset $collateral, CollateralPledge $pledge): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $collateral->branch_id);
        abort_unless((int) $pledge->collateral_asset_id === (int) $collateral->id, 404);
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
            'evidence' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:10240'],
        ]);

        if ($pledge->status === 'released') {
            return response()->json([
                'success' => true,
                'data' => CollateralResource::make($this->loadAsset($collateral->refresh(), true))->resolve($request),
            ]);
        }
        abort_unless($pledge->status === 'pledged', 409, 'Only an active pledge can be released.');
        abort_unless((int) $pledge->pledged_by !== (int) $request->user()->id, 403, 'The pledging officer cannot release their own pledge.');

        $loan = $pledge->loan()->firstOrFail();
        abort_unless(
            $loan->status === 'completed' && bccomp((string) $loan->cached_outstanding, '0', 2) === 0,
            422,
            'The linked financing obligation must be fully settled before release.'
        );

        $evidencePath = null;
        if ($request->hasFile('evidence')) {
            $file = $request->file('evidence');
            $contents = file_get_contents($file->getRealPath());
            abort_if($contents === false, 422, 'The release evidence could not be read.');
            $diskName = (string) config('filesystems.kyc_disk', 'local');
            $evidencePath = 'collateral/'.$collateral->organization_id.'/'.$collateral->id.'/release-'.Str::uuid().'.enc';
            abort_unless(Storage::disk($diskName)->put($evidencePath, Crypt::encryptString($contents)), 500, 'The encrypted evidence could not be stored.');
        }

        try {
            DB::transaction(function () use ($pledge, $collateral, $validated, $request, $evidencePath): void {
                $locked = CollateralPledge::whereKey($pledge->id)->lockForUpdate()->firstOrFail();
                if ($locked->status === 'released') {
                    return;
                }
                abort_unless($locked->status === 'pledged', 409, 'This pledge is no longer active.');
                $locked->update([
                    'status' => 'released',
                    'released_by' => $request->user()->id,
                    'released_at' => now(),
                    'release_reason' => $validated['reason'],
                    'release_evidence_path' => $evidencePath,
                ]);
                $collateral->update(['status' => 'released']);
                AuditLogger::record($request->user(), 'collateral.released', $locked, ['status' => 'pledged'], [
                    'status' => 'released',
                    'release_reason' => $validated['reason'],
                ]);
            });
        } catch (\Throwable $exception) {
            if ($evidencePath) {
                Storage::disk(config('filesystems.kyc_disk', 'local'))->delete($evidencePath);
            }
            throw $exception;
        }

        return response()->json([
            'success' => true,
            'data' => CollateralResource::make($this->loadAsset($collateral->refresh(), true))->resolve($request),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function assetRules(bool $creating = true): array
    {
        $organizationId = app(OrganizationContext::class)->id();
        $required = $creating ? 'required' : 'sometimes';

        return [
            'branch_id' => [$required, 'integer', Rule::exists('branches', 'id')->where('organization_id', $organizationId)],
            'customer_id' => [$required, 'integer', Rule::exists('customers', 'id')->where('organization_id', $organizationId)],
            'category' => [$required, Rule::in(['vehicle', 'real_estate', 'machinery', 'valuable', 'other'])],
            'lien_status' => ['sometimes', Rule::in(['none', 'disclosed', 'discharged'])],
            'name' => [$required, 'string', 'min:3', 'max:200'],
            'owner_name' => ['nullable', 'string', 'max:200'],
            'estimated_value' => ['nullable', 'numeric', 'min:0', 'max:9999999999999.99'],
            'currency_code' => [$required, 'string', 'regex:/^[A-Z]{3}$/'],
            'attributes' => ['nullable', 'array'],
            'attributes.registration_number' => ['nullable', 'string', 'max:80'],
            'attributes.chassis_number' => ['nullable', 'string', 'max:80'],
            'attributes.make' => ['nullable', 'string', 'max:80'],
            'attributes.model' => ['nullable', 'string', 'max:80'],
            'attributes.year' => ['nullable', 'integer', 'min:1900', 'max:2100'],
            'attributes.title_deed_number' => ['nullable', 'string', 'max:80'],
            'attributes.property_type' => ['nullable', 'string', 'max:60'],
            'attributes.location' => ['nullable', 'string', 'max:255'],
            'attributes.serial_number' => ['nullable', 'string', 'max:80'],
            'attributes.manufacturer' => ['nullable', 'string', 'max:120'],
        ];
    }

    private function assertBranchAccess(Request $request, int $branchId): void
    {
        abort_unless(Branch::whereKey($branchId)->exists(), 404);
        if (! in_array($request->user()->role, ['admin', 'owner'], true)) {
            abort_unless((int) $request->user()->branch_id === $branchId, 403);
        }
    }

    private function applyBranchScope(Builder $query, Request $request): void
    {
        if (! in_array($request->user()->role, ['admin', 'owner'], true)) {
            $query->where('branch_id', $request->user()->branch_id);
        }
    }

    private function applyPledgeBranchScope(Builder $query, Request $request): void
    {
        if (! in_array($request->user()->role, ['admin', 'owner'], true)) {
            $query->where('branch_id', $request->user()->branch_id);
        }
    }

    private function assertCustomerBranch(int|string $customerId, int $branchId): void
    {
        abort_unless(
            Customer::whereKey($customerId)->where('branch_id', $branchId)->exists(),
            422,
            'The asset owner must belong to the selected branch.'
        );
    }

    private function assertCurrencySupported(int $organizationId, string $currencyCode): void
    {
        $organization = Organization::find($organizationId);
        $supported = array_map('strtoupper', array_filter(array_merge(
            $organization?->supported_currencies ?? [],
            [$organization?->primary_currency]
        )));
        abort_unless($supported !== [] && in_array($currencyCode, $supported, true), 422, 'Configure this currency for the organization before registering collateral.');
    }

    private function loadAsset(CollateralAsset $asset, bool $withPrivate = false): CollateralAsset
    {
        $asset->load(['customer', 'documents', 'valuations', 'pledges.loan']);
        if ($withPrivate) {
            $asset->setAttribute('activity', AuditLog::query()
                ->where('entity_type', CollateralPledge::class)
                ->whereIn('entity_id', $asset->pledges()->pluck('id'))
                ->with('user:id,name')
                ->latest('created_at')
                ->limit(50)
                ->get()
                ->merge(
                    AuditLog::query()
                        ->where('entity_type', CollateralAsset::class)
                        ->where('entity_id', $asset->id)
                        ->with('user:id,name')
                        ->latest('created_at')
                        ->limit(50)
                        ->get()
                )
                ->sortByDesc('created_at')
                ->take(50)
                ->map(fn (AuditLog $log) => [
                    'id' => (string) $log->id,
                    'action' => str_replace('.', ' ', $log->action),
                    'actor' => $log->user?->name,
                    'occurredAt' => $log->created_at?->toIso8601String(),
                ])->values()->all());
        }

        return $asset;
    }
}
