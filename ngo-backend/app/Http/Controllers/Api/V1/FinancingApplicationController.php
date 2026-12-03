<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\FinancingApplicationResource;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\CollateralAsset;
use App\Models\Customer;
use App\Models\FinancingApplication;
use App\Models\FinancingApplicationCollateral;
use App\Models\FinancingApplicationDecision;
use App\Models\FinancingApplicationDocument;
use App\Models\FinancingApplicationGuarantor;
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

class FinancingApplicationController extends Controller
{
    private const EDITABLE_STATUSES = ['draft', 'returned_for_correction'];

    private const DOCUMENT_TYPES = [
        'identification', 'business_registration', 'supplier_quotation',
        'asset_specification', 'business_plan', 'financial_statement',
        'agreement', 'supporting', 'other',
    ];

    private const LINK_REVIEW_STATUSES = ['pending_review', 'accepted', 'rejected'];

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'branch_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(FinancingApplication::STATUSES)],
            'product' => ['nullable', Rule::in(FinancingApplication::PRODUCTS)],
            'customer_type' => ['nullable', Rule::in(['individual', 'business'])],
            'officer_id' => ['nullable', 'integer'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'amount_min' => ['nullable', 'numeric', 'min:0'],
            'amount_max' => ['nullable', 'numeric', 'min:0'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = FinancingApplication::query()
            ->with(['customer:id,name,phone,customer_code,customer_type,kyc_status', 'assignedOfficer:id,name', 'branch:id,name'])
            ->withCount(['documents', 'guarantors', 'collaterals'])
            ->latest('id');
        $this->applyBranchScope($query, $request);

        if (! empty($validated['branch_id'])) {
            $this->assertBranchAccess($request, (int) $validated['branch_id']);
            $query->where('branch_id', $validated['branch_id']);
        }
        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['product'])) {
            $query->where('product', $validated['product']);
        }
        if (! empty($validated['customer_type'])) {
            $query->where('customer_type', $validated['customer_type']);
        }
        if (! empty($validated['officer_id'])) {
            $query->where('assigned_officer_id', $validated['officer_id']);
        }
        if (! empty($validated['date_from'])) {
            $query->whereDate('created_at', '>=', $validated['date_from']);
        }
        if (! empty($validated['date_to'])) {
            $query->whereDate('created_at', '<=', $validated['date_to']);
        }
        if (isset($validated['amount_min'])) {
            $query->where('requested_amount', '>=', $validated['amount_min']);
        }
        if (isset($validated['amount_max'])) {
            $query->where('requested_amount', '<=', $validated['amount_max']);
        }
        if (! empty($validated['search'])) {
            $term = '%'.str_replace(['%', '_'], '', $validated['search']).'%';
            $query->where(function (Builder $inner) use ($term): void {
                $inner->where('reference', 'ilike', $term)
                    ->orWhereHas('customer', function (Builder $customer) use ($term): void {
                        $customer->where('name', 'ilike', $term)
                            ->orWhere('phone', 'ilike', $term)
                            ->orWhere('customer_code', 'ilike', $term);
                    })
                    ->orWhere('product_payload->business_name', 'ilike', $term);
            });
        }

        $perPage = (int) ($validated['per_page'] ?? 25);
        $result = $query->paginate($perPage)->withQueryString();

        return response()->json([
            'success' => true,
            'data' => FinancingApplicationResource::collection($result->items())->resolve($request),
            'meta' => [
                'currentPage' => $result->currentPage(),
                'lastPage' => $result->lastPage(),
                'perPage' => $result->perPage(),
                'total' => $result->total(),
            ],
        ]);
    }

    public function summary(Request $request): JsonResponse
    {
        $query = FinancingApplication::query();
        $this->applyBranchScope($query, $request);

        $counts = (clone $query)
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $activeStatuses = ['submitted', 'under_review', 'returned_for_correction', 'resubmitted'];
        $awaiting = (clone $query)->whereIn('status', ['submitted', 'resubmitted'])->count();
        $inReview = (clone $query)->where('status', 'under_review')->count();

        return response()->json(['success' => true, 'data' => [
            'total' => $counts->sum(),
            'byStatus' => $counts,
            'activePipeline' => $counts->only($activeStatuses)->sum(),
            'awaitingApproval' => $awaiting,
            'underReview' => $inReview,
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->applicationRules(true));
        $organization = $request->attributes->get('organization');
        $customer = Customer::whereKey($validated['customer_id'])->firstOrFail();
        $this->assertBranchAccess($request, (int) $validated['branch_id']);
        $this->assertCustomerBranch($customer, (int) $validated['branch_id']);
        $this->assertProductAllowed($organization, (string) $validated['product'], $customer, (string) $validated['requested_amount']);
        $this->assertProductPayload((string) $validated['product'], $validated['product_payload'] ?? []);
        $this->assertCurrencySupported($organization, (string) $validated['currency_code']);

        $application = DB::transaction(function () use ($validated, $customer, $request): FinancingApplication {
            $application = FinancingApplication::create([
                'branch_id' => $validated['branch_id'],
                'customer_id' => $customer->id,
                'reference' => $this->nextReference(),
                'product' => $validated['product'],
                'customer_type' => $customer->customer_type === 'business' ? 'business' : 'individual',
                'requested_amount' => $validated['requested_amount'],
                'currency_code' => $validated['currency_code'],
                'product_payload' => $validated['product_payload'] ?? null,
                'assessment' => $validated['assessment'] ?? null,
                'status' => 'draft',
                'assigned_officer_id' => $validated['assigned_officer_id'] ?? null,
                'created_by' => $request->user()->id,
            ]);
            $this->recordDecision($application, $request->user(), 'created', null, 'draft');

            return $application;
        });

        return response()->json([
            'success' => true,
            'data' => FinancingApplicationResource::make($this->loadApplication($application->fresh(), true))->resolve($request),
        ], Response::HTTP_CREATED);
    }

    public function show(Request $request, FinancingApplication $financingApplication): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $financingApplication->branch_id);

        return response()->json([
            'success' => true,
            'data' => FinancingApplicationResource::make($this->loadApplication($financingApplication, true))->resolve($request),
        ]);
    }

    public function update(Request $request, FinancingApplication $financingApplication): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $financingApplication->branch_id);
        abort_unless(in_array($financingApplication->status, self::EDITABLE_STATUSES, true), 409, 'Only draft or returned applications can be edited.');

        $validated = $request->validate($this->applicationRules(false));
        $organization = $request->attributes->get('organization');
        $customer = isset($validated['customer_id'])
            ? Customer::whereKey($validated['customer_id'])->firstOrFail()
            : $financingApplication->customer;
        $branchId = (int) ($validated['branch_id'] ?? $financingApplication->branch_id);
        $this->assertCustomerBranch($customer, $branchId);
        $product = (string) ($validated['product'] ?? $financingApplication->product);
        $amount = (string) ($validated['requested_amount'] ?? $financingApplication->requested_amount);
        $this->assertProductAllowed($organization, $product, $customer, $amount);
        if (isset($validated['product_payload'])) {
            $this->assertProductPayload($product, $validated['product_payload']);
        }
        if (isset($validated['currency_code'])) {
            $this->assertCurrencySupported($organization, (string) $validated['currency_code']);
        }

        $old = $financingApplication->only(['branch_id', 'customer_id', 'product', 'requested_amount', 'currency_code', 'status']);
        $financingApplication->fill([
            'branch_id' => $branchId,
            'customer_id' => $customer->id,
            'product' => $product,
            'customer_type' => $customer->customer_type === 'business' ? 'business' : 'individual',
            'requested_amount' => $amount,
            'currency_code' => $validated['currency_code'] ?? $financingApplication->currency_code,
            'product_payload' => $validated['product_payload'] ?? $financingApplication->product_payload,
            'assessment' => $validated['assessment'] ?? $financingApplication->assessment,
            'assigned_officer_id' => array_key_exists('assigned_officer_id', $validated)
                ? $validated['assigned_officer_id']
                : $financingApplication->assigned_officer_id,
        ])->save();

        AuditLogger::record($request->user(), 'financing_application.updated', $financingApplication, $old, $financingApplication->only(array_keys($old)));

        return response()->json([
            'success' => true,
            'data' => FinancingApplicationResource::make($this->loadApplication($financingApplication->fresh(), true))->resolve($request),
        ]);
    }

    public function submit(Request $request, FinancingApplication $financingApplication): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $financingApplication->branch_id);
        $resubmit = $financingApplication->status === 'returned_for_correction';
        abort_unless(in_array($financingApplication->status, ['draft', 'returned_for_correction'], true), 409, 'This application cannot be submitted.');

        $organization = $request->attributes->get('organization');
        $this->assertSubmissionReady($organization, $financingApplication);

        $from = $financingApplication->status;
        $financingApplication->update([
            'status' => $resubmit ? 'resubmitted' : 'submitted',
            'submitted_by' => $request->user()->id,
            'submitted_at' => now(),
            'decision_reason' => null,
        ]);
        $this->recordDecision($financingApplication->fresh(), $request->user(), $resubmit ? 'resubmitted' : 'submitted', $from, $financingApplication->status);
        AuditLogger::record($request->user(), 'financing_application.submitted', $financingApplication, ['status' => $from], ['status' => $financingApplication->status]);

        return response()->json([
            'success' => true,
            'data' => FinancingApplicationResource::make($this->loadApplication($financingApplication->fresh(), true))->resolve($request),
        ]);
    }

    public function decision(Request $request, FinancingApplication $financingApplication): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $financingApplication->branch_id);
        $validated = $request->validate([
            'action' => ['required', Rule::in(['start_review', 'return', 'approve', 'reject', 'cancel'])],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $action = $validated['action'];
        $notes = $validated['notes'] ?? null;
        $from = $financingApplication->status;

        if ($action === 'cancel') {
            abort_unless(
                in_array($request->user()->role, ['admin', 'manager'], true)
                    || (int) $financingApplication->created_by === (int) $request->user()->id,
                403,
                'Only the applicant or a reviewer can cancel an application.'
            );
            $this->transition($financingApplication, ['draft', 'submitted', 'resubmitted', 'returned_for_correction'], 'cancelled', $request, $notes);
        } else {
            abort_unless(in_array($request->user()->role, ['admin', 'manager'], true), 403, 'Only reviewers can decide on applications.');
            match ($action) {
                'start_review' => $this->transition($financingApplication, ['submitted', 'resubmitted'], 'under_review', $request, $notes),
                'return' => $this->transition($financingApplication, ['under_review'], 'returned_for_correction', $request, $notes, true),
                'approve' => $this->approve($financingApplication, $request, $notes),
                'reject' => $this->transition($financingApplication, ['under_review'], 'rejected', $request, $notes, true),
            };
        }

        $financingApplication->refresh();
        $this->recordDecision($financingApplication, $request->user(), $action, $from, $financingApplication->status, $notes);
        AuditLogger::record($request->user(), 'financing_application.'.$action, $financingApplication, ['status' => $from], ['status' => $financingApplication->status, 'notes' => $notes]);

        return response()->json([
            'success' => true,
            'data' => FinancingApplicationResource::make($this->loadApplication($financingApplication, true))->resolve($request),
        ]);
    }

    public function uploadDocument(Request $request, FinancingApplication $financingApplication): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $financingApplication->branch_id);
        abort_unless(! in_array($financingApplication->status, ['approved', 'rejected', 'cancelled'], true), 409, 'Documents cannot be added to a closed application.');
        $validated = $request->validate([
            'document_type' => ['required', Rule::in(self::DOCUMENT_TYPES)],
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
        ]);

        $file = $validated['file'];
        $contents = file_get_contents($file->getRealPath());
        abort_if($contents === false, 422, 'The uploaded document could not be read.');
        $diskName = (string) config('filesystems.kyc_disk', 'local');
        $path = 'financing-applications/'.$financingApplication->organization_id.'/'.$financingApplication->id.'/'.Str::uuid().'.enc';
        abort_unless(Storage::disk($diskName)->put($path, Crypt::encryptString($contents)), 500, 'The encrypted document could not be stored.');

        try {
            $document = FinancingApplicationDocument::create([
                'branch_id' => $financingApplication->branch_id,
                'financing_application_id' => $financingApplication->id,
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

        AuditLogger::record($request->user(), 'financing_application.document_uploaded', $document, null, [
            'financing_application_id' => $financingApplication->id,
            'document_type' => $document->document_type,
        ]);

        return response()->json([
            'success' => true,
            'data' => FinancingApplicationResource::make($this->loadApplication($financingApplication->fresh(), true))->resolve($request),
        ], Response::HTTP_CREATED);
    }

    public function downloadDocument(Request $request, FinancingApplication $financingApplication, FinancingApplicationDocument $document): Response
    {
        $this->assertBranchAccess($request, (int) $financingApplication->branch_id);
        abort_unless((int) $document->financing_application_id === (int) $financingApplication->id, 404);
        $ciphertext = Storage::disk($document->storage_disk)->get($document->storage_path);
        abort_unless(is_string($ciphertext), 404, 'Document not found.');
        $contents = Crypt::decryptString($ciphertext);

        AuditLogger::record($request->user(), 'financing_application.document_accessed', $document, null, [
            'financing_application_id' => $financingApplication->id,
            'document_type' => $document->document_type,
        ]);

        return response($contents, 200, [
            'Content-Type' => $document->mime_type,
            'Content-Disposition' => 'inline; filename="'.str_replace('"', '', $document->original_name).'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function attachGuarantor(Request $request, FinancingApplication $financingApplication): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $financingApplication->branch_id);
        abort_unless(in_array($financingApplication->status, ['draft', 'returned_for_correction', 'submitted', 'resubmitted', 'under_review'], true), 409, 'Guarantors cannot be linked to a closed application.');
        $validated = $request->validate([
            'guarantor_id' => ['required', 'integer', Rule::exists('guarantors', 'id')->where('organization_id', $financingApplication->organization_id)],
        ]);

        $link = FinancingApplicationGuarantor::firstOrCreate(
            ['financing_application_id' => $financingApplication->id, 'guarantor_id' => $validated['guarantor_id']],
            ['branch_id' => $financingApplication->branch_id, 'status' => 'pending_review']
        );

        return response()->json(['success' => true, 'data' => $this->serializeLink($link)], $link->wasRecentlyCreated ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    public function detachGuarantor(Request $request, FinancingApplication $financingApplication, FinancingApplicationGuarantor $link): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $financingApplication->branch_id);
        abort_unless((int) $link->financing_application_id === (int) $financingApplication->id, 404);
        abort_unless(in_array($financingApplication->status, ['draft', 'returned_for_correction'], true), 409, 'Guarantors can only be removed before submission.');
        $link->delete();

        return response()->json(['success' => true]);
    }

    public function reviewGuarantorLink(Request $request, FinancingApplication $financingApplication, FinancingApplicationGuarantor $link): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $financingApplication->branch_id);
        abort_unless((int) $link->financing_application_id === (int) $financingApplication->id, 404);
        abort_unless(in_array($request->user()->role, ['admin', 'manager'], true), 403);
        abort_unless(in_array($financingApplication->status, ['under_review', 'approved'], true), 409, 'Linked guarantors can only be reviewed while the application is under review or approved.');
        $validated = $request->validate([
            'status' => ['required', Rule::in(['pending_review', 'accepted', 'rejected'])],
            'review_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $link->update([
            'status' => $validated['status'],
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
            'review_notes' => $validated['review_notes'] ?? null,
        ]);
        $this->recordDecision($financingApplication, $request->user(), 'guarantor_link_reviewed', null, null, $validated['review_notes'] ?? null, [
            'guarantor_id' => $link->guarantor_id,
            'status' => $validated['status'],
        ]);

        return response()->json(['success' => true, 'data' => FinancingApplicationResource::make($this->loadApplication($financingApplication->fresh(), true))->resolve($request)]);
    }

    public function attachCollateral(Request $request, FinancingApplication $financingApplication): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $financingApplication->branch_id);
        abort_unless(in_array($financingApplication->status, ['draft', 'returned_for_correction', 'submitted', 'resubmitted', 'under_review'], true), 409, 'Collateral cannot be linked to a closed application.');
        $validated = $request->validate([
            'collateral_asset_id' => ['required', 'integer', Rule::exists('collateral_assets', 'id')->where('organization_id', $financingApplication->organization_id)],
        ]);

        $asset = CollateralAsset::findOrFail($validated['collateral_asset_id']);
        abort_unless((int) $asset->branch_id === (int) $financingApplication->branch_id, 422, 'The collateral must belong to the application branch.');
        abort_unless((int) $asset->customer_id === (int) $financingApplication->customer_id, 422, 'The collateral owner must match the application customer.');
        abort_unless($asset->status === 'available', 422, 'Only verified, unpledged collateral can secure a financing application.');

        $link = FinancingApplicationCollateral::firstOrCreate(
            ['financing_application_id' => $financingApplication->id, 'collateral_asset_id' => $asset->id],
            ['branch_id' => $financingApplication->branch_id, 'status' => 'pending_review']
        );

        return response()->json(['success' => true, 'data' => $this->serializeLink($link)], $link->wasRecentlyCreated ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    public function detachCollateral(Request $request, FinancingApplication $financingApplication, FinancingApplicationCollateral $link): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $financingApplication->branch_id);
        abort_unless((int) $link->financing_application_id === (int) $financingApplication->id, 404);
        abort_unless(in_array($financingApplication->status, ['draft', 'returned_for_correction'], true), 409, 'Collateral can only be removed before submission.');
        $link->delete();

        return response()->json(['success' => true]);
    }

    public function reviewCollateralLink(Request $request, FinancingApplication $financingApplication, FinancingApplicationCollateral $link): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $financingApplication->branch_id);
        abort_unless((int) $link->financing_application_id === (int) $financingApplication->id, 404);
        abort_unless(in_array($request->user()->role, ['admin', 'manager'], true), 403);
        abort_unless(in_array($financingApplication->status, ['under_review', 'approved'], true), 409, 'Linked collateral can only be reviewed while the application is under review or approved.');
        $validated = $request->validate([
            'status' => ['required', Rule::in(['pending_review', 'accepted', 'rejected'])],
            'review_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $link->update([
            'status' => $validated['status'],
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
            'review_notes' => $validated['review_notes'] ?? null,
        ]);
        $this->recordDecision($financingApplication, $request->user(), 'collateral_link_reviewed', null, null, $validated['review_notes'] ?? null, [
            'collateral_asset_id' => $link->collateral_asset_id,
            'status' => $validated['status'],
        ]);

        return response()->json(['success' => true, 'data' => FinancingApplicationResource::make($this->loadApplication($financingApplication->fresh(), true))->resolve($request)]);
    }

    private function transition(FinancingApplication $application, array $fromStatuses, string $toStatus, Request $request, ?string $notes, bool $notesRequired = false): void
    {
        abort_unless(in_array($application->status, $fromStatuses, true), 409, 'This application cannot move to "'.$toStatus.'" from its current status.');
        if ($notesRequired) {
            abort_if(blank($notes), 422, 'A reason is required for this decision.');
        }

        $update = ['status' => $toStatus];
        if ($toStatus === 'under_review') {
            $update['reviewed_by'] = $request->user()->id;
            $update['reviewed_at'] = now();
        }
        if (in_array($toStatus, ['approved', 'rejected', 'returned_for_correction'], true)) {
            $update['decided_by'] = $request->user()->id;
            $update['decided_at'] = now();
            $update['decision_reason'] = $notes;
        }
        $application->update($update);
    }

    private function approve(FinancingApplication $application, Request $request, ?string $notes): void
    {
        abort_unless($application->status === 'under_review', 409, 'The application must be under review before approval.');
        abort_if(
            in_array((int) $request->user()->id, array_filter([(int) $application->submitted_by, (int) $application->created_by]), true),
            403,
            'The submitting user cannot approve their own application.'
        );

        $application->update([
            'status' => 'approved',
            'decided_by' => $request->user()->id,
            'decided_at' => now(),
            'decision_reason' => $notes,
        ]);
    }

    private function assertSubmissionReady(Organization $organization, FinancingApplication $application): void
    {
        $settings = $organization->settings ?? [];
        $policy = $settings['financing_products'] ?? [];
        $productPolicy = $policy['products'][$application->product] ?? [];

        abort_unless(($productPolicy['enabled'] ?? true) === true, 422, 'This financing product is not enabled for the organization.');
        abort_if(
            ($policy['allow_unverified_kyc'] ?? false) !== true
                && $application->customer?->kyc_status !== 'verified',
            422,
            'The customer KYC verification must be completed before submission.'
        );

        $payload = $application->product_payload ?? [];
        foreach ($this->requiredPayloadKeys($application->product) as $key) {
            abort_if(blank($payload[$key] ?? null), 422, 'Missing required product information: '.$key.'.');
        }
        foreach (($productPolicy['required_documents'] ?? []) as $type) {
            abort_unless(
                $application->documents()->where('document_type', $type)->exists(),
                422,
                'A required document ('.$type.') has not been uploaded.'
            );
        }
        $min = $productPolicy['min_amount'] ?? null;
        $max = $productPolicy['max_amount'] ?? null;
        abort_if($min !== null && (float) $application->requested_amount < (float) $min, 422, 'The requested amount is below the product minimum.');
        abort_if($max !== null && (float) $application->requested_amount > (float) $max, 422, 'The requested amount exceeds the product maximum.');
    }

    private function requiredPayloadKeys(string $product): array
    {
        return match ($product) {
            'murabaha' => ['murabaha_category', 'description', 'supplier', 'estimated_purchase_cost', 'intended_use'],
            'ijara' => ['asset_description', 'asset_category', 'supplier', 'estimated_acquisition_cost', 'intended_use', 'lease_duration_months', 'rental_frequency', 'asset_location'],
            'musharaka' => ['investment_category', 'business_name', 'business_sector', 'business_description', 'business_location', 'total_capital_requirement', 'applicant_contribution', 'requested_contribution', 'ownership_percent', 'profit_share_percent'],
            default => [],
        };
    }

    private function assertProductPayload(string $product, array $payload): void
    {
        $rules = match ($product) {
            'murabaha' => [
                'murabaha_category' => ['required', Rule::in(['asset', 'inventory'])],
                'description' => ['required', 'string', 'max:500'],
                'quantity' => ['nullable', 'integer', 'min:1'],
                'supplier' => ['required', 'string', 'max:200'],
                'supplier_contact' => ['nullable', 'string', 'max:120'],
                'estimated_purchase_cost' => ['required', 'numeric', 'min:0'],
                'intended_use' => ['required', 'string', 'max:500'],
                'supplier_quotation_ref' => ['nullable', 'string', 'max:120'],
            ],
            'ijara' => [
                'asset_description' => ['required', 'string', 'max:500'],
                'asset_category' => ['required', 'string', 'max:120'],
                'supplier' => ['required', 'string', 'max:200'],
                'estimated_acquisition_cost' => ['required', 'numeric', 'min:0'],
                'intended_use' => ['required', 'string', 'max:500'],
                'lease_duration_months' => ['required', 'integer', 'min:1', 'max:360'],
                'rental_frequency' => ['required', Rule::in(['weekly', 'biweekly', 'monthly'])],
                'asset_location' => ['required', 'string', 'max:255'],
            ],
            'musharaka' => [
                'investment_category' => ['required', Rule::in(['existing_business', 'new_business'])],
                'business_name' => ['required', 'string', 'max:200'],
                'business_sector' => ['required', 'string', 'max:120'],
                'business_description' => ['required', 'string', 'max:1000'],
                'business_location' => ['required', 'string', 'max:255'],
                'business_plan_summary' => ['nullable', 'string', 'max:2000'],
                'existing_valuation' => ['nullable', 'numeric', 'min:0'],
                'total_capital_requirement' => ['required', 'numeric', 'min:0'],
                'applicant_contribution' => ['required', 'numeric', 'min:0'],
                'requested_contribution' => ['required', 'numeric', 'min:0'],
                'ownership_percent' => ['required', 'numeric', 'min:0', 'max:100'],
                'profit_share_percent' => ['required', 'numeric', 'min:0', 'max:100'],
                'management_responsibilities' => ['nullable', 'string', 'max:1000'],
            ],
            default => [],
        };

        validator($payload, $rules)->validate();
    }

    private function applicationRules(bool $creating): array
    {
        $organizationId = app(OrganizationContext::class)->id();
        $required = $creating ? 'required' : 'sometimes';

        return [
            'branch_id' => [$required, 'integer', Rule::exists('branches', 'id')->where('organization_id', $organizationId)],
            'customer_id' => [$required, 'integer', Rule::exists('customers', 'id')->where('organization_id', $organizationId)],
            'product' => [$required, Rule::in(FinancingApplication::PRODUCTS)],
            'requested_amount' => [$required, 'numeric', 'min:0.01', 'max:9999999999999.99'],
            'currency_code' => [$required, 'string', 'regex:/^[A-Z]{3}$/'],
            'product_payload' => ['nullable', 'array'],
            'assessment' => ['nullable', 'array'],
            'assessment.monthly_income' => ['nullable', 'numeric', 'min:0'],
            'assessment.monthly_expenses' => ['nullable', 'numeric', 'min:0'],
            'assessment.existing_obligations' => ['nullable', 'numeric', 'min:0'],
            'assessment.business_revenue' => ['nullable', 'numeric', 'min:0'],
            'assessment.business_expenses' => ['nullable', 'numeric', 'min:0'],
            'assessment.affordability_notes' => ['nullable', 'string', 'max:2000'],
            'assessment.risk_notes' => ['nullable', 'string', 'max:2000'],
            'assigned_officer_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
        ];
    }

    private function assertProductAllowed(Organization $organization, string $product, Customer $customer, string $amount): void
    {
        $settings = $organization->settings ?? [];
        $policy = $settings['financing_products']['products'][$product] ?? [];
        abort_unless(($policy['enabled'] ?? true) === true, 422, 'This financing product is not enabled for the organization.');

        $allowedTypes = $policy['customer_types'] ?? ['individual', 'business'];
        $customerType = $customer->customer_type === 'business' ? 'business' : 'individual';
        abort_unless(in_array($customerType, $allowedTypes, true), 422, 'This customer type is not eligible for the selected product.');

        $min = $policy['min_amount'] ?? null;
        $max = $policy['max_amount'] ?? null;
        abort_if($min !== null && (float) $amount < (float) $min, 422, 'The requested amount is below the product minimum.');
        abort_if($max !== null && (float) $amount > (float) $max, 422, 'The requested amount exceeds the product maximum.');
    }

    private function nextReference(): string
    {
        $organizationId = app(OrganizationContext::class)->id();
        do {
            $reference = 'FA-'.strtoupper(Str::random(10));
        } while (FinancingApplication::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('reference', $reference)
            ->exists());

        return $reference;
    }

    private function recordDecision(FinancingApplication $application, $user, string $action, ?string $from, ?string $to, ?string $notes = null, ?array $meta = null): void
    {
        FinancingApplicationDecision::create([
            'financing_application_id' => $application->id,
            'user_id' => $user->id,
            'action' => $action,
            'from_status' => $from,
            'to_status' => $to,
            'notes' => $notes,
            'meta' => $meta,
        ]);
    }

    private function serializeLink(FinancingApplicationGuarantor|FinancingApplicationCollateral $link): array
    {
        return [
            'id' => (string) $link->id,
            'status' => $link->status,
            'financingApplicationId' => (string) $link->financing_application_id,
        ];
    }

    private function loadApplication(FinancingApplication $application, bool $withPrivate = false): FinancingApplication
    {
        $application->load([
            'customer:id,name,phone,customer_code,customer_type,kyc_status,nid,address',
            'branch:id,name',
            'assignedOfficer:id,name',
            'creator:id,name',
            'submitter:id,name',
            'documents.uploader:id,name',
            'guarantors.guarantor:id,reference,full_name,phone,status',
            'collaterals.collateral:id,reference,name,category,status,currency_code,assessed_value',
        ]);
        if ($withPrivate) {
            $application->setAttribute('activity', AuditLog::query()
                ->where('entity_type', FinancingApplication::class)
                ->where('entity_id', $application->id)
                ->with('user:id,name')
                ->latest('created_at')
                ->limit(50)
                ->get()
                ->map(fn (AuditLog $log) => [
                    'id' => (string) $log->id,
                    'action' => str_replace('.', ' ', $log->action),
                    'actor' => $log->user?->name,
                    'occurredAt' => $log->created_at?->toIso8601String(),
                ])->values()->all());
        }

        return $application;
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

    private function assertCustomerBranch(Customer $customer, int $branchId): void
    {
        abort_unless((int) $customer->branch_id === $branchId, 422, 'The customer must belong to the selected branch.');
    }

    private function assertCurrencySupported(Organization $organization, string $currencyCode): void
    {
        $supported = array_map('strtoupper', array_filter(array_merge(
            $organization->supported_currencies ?? [],
            [$organization->primary_currency]
        )));
        abort_unless($supported !== [] && in_array($currencyCode, $supported, true), 422, 'Configure this currency for the organization before submitting an application.');
    }
}
