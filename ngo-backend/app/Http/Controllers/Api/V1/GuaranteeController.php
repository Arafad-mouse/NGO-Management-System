<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\GuaranteeResource;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\FinancingContract;
use App\Models\Guarantee;
use App\Models\GuaranteeApproval;
use App\Models\GuaranteeDispute;
use App\Models\GuaranteeRelease;
use App\Models\Guarantor;
use App\Models\GuarantorConsent;
use App\Models\Loan;
use App\Models\Organization;
use App\Services\AuditLogger;
use App\Services\GuarantorExposureService;
use App\Support\OrganizationContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class GuaranteeController extends Controller
{
    public function __construct(private GuarantorExposureService $exposure) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::in([
                'pending_approval', 'approved', 'active', 'released', 'expired', 'rejected', 'under_dispute',
            ])],
            'guarantor_id' => ['nullable', 'integer'],
            'branch_id' => ['nullable', 'integer'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = Guarantee::query()->with([
            'guarantor', 'customer', 'loan', 'approvals', 'consent', 'release',
        ])->latest('id');
        $this->applyBranchScope($query, $request);

        if (! empty($validated['branch_id'])) {
            $this->assertBranchAccess($request, (int) $validated['branch_id']);
            $query->where('branch_id', $validated['branch_id']);
        }
        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['guarantor_id'])) {
            $query->where('guarantor_id', $validated['guarantor_id']);
        }
        if (! empty($validated['date_from'])) {
            $query->whereDate('created_at', '>=', $validated['date_from']);
        }
        if (! empty($validated['date_to'])) {
            $query->whereDate('created_at', '<=', $validated['date_to']);
        }
        if (! empty($validated['search'])) {
            $term = $validated['search'];
            $query->where(function (Builder $builder) use ($term): void {
                $builder->where('reference', 'like', "%{$term}%")
                    ->orWhere('contract_id', 'like', "%{$term}%")
                    ->orWhereHas('guarantor', fn (Builder $guarantor) => $guarantor
                        ->where('full_name', 'like', "%{$term}%")
                        ->orWhere('reference', 'like', "%{$term}%"))
                    ->orWhereHas('customer', fn (Builder $customer) => $customer
                        ->where('name', 'like', "%{$term}%")
                        ->orWhere('customer_code', 'like', "%{$term}%"));
            });
        }

        $paginator = $query->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'success' => true,
            'data' => GuaranteeResource::collection($paginator->getCollection())->resolve($request),
            'meta' => [
                'currentPage' => $paginator->currentPage(),
                'lastPage' => $paginator->lastPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'guarantor_id' => ['required', 'integer'],
            'loan_id' => ['required_without:financing_contract_id', 'nullable', 'integer'],
            'financing_contract_id' => ['required_without:loan_id', 'nullable', 'integer'],
            'relationship' => ['required', 'string', 'max:100'],
            'proposed_amount' => ['required', 'numeric', 'gt:0', 'max:9999999999999.99'],
            'currency_code' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
            'start_date' => ['required', 'date'],
            'expiry_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'conditions' => ['nullable', 'string', 'max:4000'],
            'consent_confirmed' => ['accepted'],
            'consent_method' => ['required', Rule::in(['in_person', 'digital', 'written'])],
            'terms_version' => ['required', 'string', 'max:100'],
            'consented_name' => ['required', 'string', 'max:150'],
            'consent_evidence' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:10240'],
        ]);
        if ($validated['consent_method'] === 'written') {
            $request->validate(['consent_evidence' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:10240']]);
        }

        $organizationId = app(OrganizationContext::class)->id();
        $organization = Organization::findOrFail($organizationId);
        $this->assertCurrencySupported($organization, $validated['currency_code']);
        $storedEvidencePath = null;
        try {
            $guarantee = DB::transaction(function () use ($request, $validated, $organization, &$storedEvidencePath): Guarantee {
                $guarantor = Guarantor::whereKey($validated['guarantor_id'])->lockForUpdate()->firstOrFail();
                $this->assertBranchAccess($request, (int) $guarantor->branch_id);
                // Guarantee may bind either to an active legacy loan or to a
                // pre-release financing contract (murabaha procurement chain).
                $financingContract = null;
                if (! empty($validated['financing_contract_id'])) {
                    $financingContract = FinancingContract::whereKey($validated['financing_contract_id'])->lockForUpdate()->firstOrFail();
                    abort_unless(in_array($financingContract->status, ['pending_disbursement', 'purchased', 'ownership_verified'], true), 422, 'The financing contract is not eligible for a guarantee.');
                    abort_unless((int) $financingContract->organization_id === (int) $guarantor->organization_id, 422, 'The financing contract belongs to another organization.');
                    $loan = null;
                    $customer = Customer::whereKey($financingContract->customer_id)->firstOrFail();
                    $contractBranchId = (int) $financingContract->branch_id;
                    $coverageCeiling = (string) $financingContract->total_payable_amount;
                    $contractType = 'financing_contract';
                    $contractRef = $financingContract->reference;
                } else {
                    $loan = Loan::whereKey($validated['loan_id'])->lockForUpdate()->firstOrFail();
                    abort_unless(in_array($loan->status, ['active', 'overdue'], true), 422, 'The financing contract is not eligible for a guarantee.');
                    $customer = Customer::whereKey($loan->customer_id)->firstOrFail();
                    $contractBranchId = (int) $loan->branch_id;
                    $coverageCeiling = (string) $loan->cached_outstanding;
                    $contractType = 'legacy_mfi_loan';
                    $contractRef = (string) $loan->id;
                }

                abort_unless($guarantor->status === 'verified', 422, 'The guarantor must be verified before a commitment is proposed.');
                abort_unless(
                    $guarantor->assessments()->where('status', 'verified')->where('currency_code', $validated['currency_code'])->exists(),
                    422,
                    'A verified financial assessment in the commitment currency is required.'
                );
                abort_unless($customer->status === 'active' && $customer->kyc_status === 'verified', 422, 'The contract customer must have verified KYC.');
                abort_unless(
                    $contractBranchId === (int) $guarantor->branch_id
                    && (int) $customer->branch_id === (int) $guarantor->branch_id,
                    422,
                    'The guarantor and financing contract must belong to the same branch.'
                );
                abort_unless(
                    bccomp((string) $validated['proposed_amount'], $coverageCeiling, 2) <= 0,
                    422,
                    'Guarantee coverage cannot exceed the current contractual obligation.'
                );
                abort_if(
                    $guarantor->guarantees()
                        ->where('contract_type', $contractType)
                        ->where('contract_id', $contractRef)
                        ->whereIn('status', ['pending_approval', 'approved', 'active', 'under_dispute'])
                        ->exists(),
                    409,
                    'This guarantor already has a pending or active commitment for the selected contract.'
                );
                $this->exposure->assertCanReserve(
                    $guarantor,
                    (string) $validated['proposed_amount'],
                    $validated['currency_code'],
                    null,
                    false
                );

                $guarantee = Guarantee::create([
                    'branch_id' => $guarantor->branch_id,
                    'reference' => 'GUA-'.Str::upper(Str::random(10)),
                    'guarantor_id' => $guarantor->id,
                    'customer_id' => $customer->id,
                    'loan_id' => $loan?->id,
                    'contract_type' => $contractType,
                    'contract_id' => $contractRef,
                    'relationship' => $validated['relationship'],
                    'proposed_amount' => $validated['proposed_amount'],
                    'currency_code' => $validated['currency_code'],
                    'start_date' => $validated['start_date'],
                    'expiry_date' => $validated['expiry_date'] ?? null,
                    'conditions' => $validated['conditions'] ?? null,
                    'status' => 'pending_approval',
                    'proposed_by' => $request->user()->id,
                    'proposed_at' => now(),
                ]);

                if ($request->file('consent_evidence')) {
                    $storedEvidencePath = $this->storeEncryptedFile(
                        $request->file('consent_evidence'),
                        'guarantees/'.$organization->id.'/'.$guarantee->id.'/consent'
                    );
                }
                GuarantorConsent::create([
                    'branch_id' => $guarantor->branch_id,
                    'guarantor_id' => $guarantor->id,
                    'guarantee_id' => $guarantee->id,
                    'consent_type' => 'guarantee',
                    'terms_version' => $validated['terms_version'],
                    'method' => $validated['consent_method'],
                    'consented_name' => $validated['consented_name'],
                    'coverage_amount' => $validated['proposed_amount'],
                    'currency_code' => $validated['currency_code'],
                    'contract_type' => $guarantee->contract_type,
                    'contract_id' => $guarantee->contract_id,
                    'conditions_snapshot' => ['conditions' => $guarantee->conditions],
                    'evidence_path' => $storedEvidencePath,
                    'captured_by' => $request->user()->id,
                    'consented_at' => now(),
                ]);
                AuditLogger::record($request->user(), 'guarantee.proposed', $guarantee, null, [
                    'reference' => $guarantee->reference,
                    'guarantor_id' => $guarantor->id,
                    'customer_id' => $customer->id,
                    'contract_type' => $guarantee->contract_type,
                    'proposed_amount' => (string) $guarantee->proposed_amount,
                    'currency_code' => $guarantee->currency_code,
                    'status' => $guarantee->status,
                ]);

                return $guarantee;
            });
        } catch (\Throwable $exception) {
            if ($storedEvidencePath) {
                Storage::disk(config('filesystems.kyc_disk', 'local'))->delete($storedEvidencePath);
            }
            throw $exception;
        }

        return response()->json([
            'success' => true,
            'data' => GuaranteeResource::make($this->loadGuarantee($guarantee))->resolve($request),
        ], Response::HTTP_CREATED);
    }

    public function approve(Request $request, Guarantee $guarantee): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $guarantee->branch_id);
        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'approved_amount' => ['required_if:decision,approved', 'nullable', 'numeric', 'gt:0', 'max:9999999999999.99'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if (in_array($guarantee->status, ['approved', 'active'], true)) {
            $existing = $guarantee->approvals()->latest('id')->first();
            abort_unless(
                $validated['decision'] === 'approved'
                &&
                $existing
                && $existing->decision === 'approved'
                && bccomp((string) $existing->approved_amount, (string) $validated['approved_amount'], 2) === 0,
                409,
                'This guarantee already has a different approval decision.'
            );

            return response()->json(['success' => true, 'data' => GuaranteeResource::make($this->loadGuarantee($guarantee))->resolve($request)]);
        }
        abort_unless($guarantee->status === 'pending_approval', 409, 'This guarantee is not awaiting approval.');
        abort_unless((int) $guarantee->proposed_by !== (int) $request->user()->id, 403, 'The proposer cannot approve their own guarantee.');

        $amount = $validated['decision'] === 'approved' ? (string) $validated['approved_amount'] : null;
        if ($amount !== null) {
            abort_unless(bccomp($amount, (string) $guarantee->proposed_amount, 2) <= 0, 422, 'Approved coverage cannot exceed the consented proposal.');
        }

        DB::transaction(function () use ($guarantee, $request, $validated, $amount): void {
            $locked = Guarantee::whereKey($guarantee->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending_approval') {
                abort(409, 'This guarantee was reviewed by another user.');
            }
            if ($validated['decision'] === 'approved') {
                abort_unless($locked->consent()->exists(), 422, 'Specific guarantee consent is required before approval.');
                abort_unless($locked->guarantor()->where('status', 'verified')->exists(), 422, 'The guarantor is no longer verified.');
                $this->exposure->assertCanReserve(
                    $locked->guarantor,
                    $amount,
                    $locked->currency_code,
                    $locked->id
                );
            }
            GuaranteeApproval::create([
                'branch_id' => $locked->branch_id,
                'guarantee_id' => $locked->id,
                'decision' => $validated['decision'],
                'approved_amount' => $amount,
                'notes' => $validated['notes'] ?? null,
                'reviewed_by' => $request->user()->id,
                'decided_at' => now(),
            ]);
            $locked->update([
                'status' => $validated['decision'],
                'approved_amount' => $amount,
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
            ]);
            AuditLogger::record($request->user(), 'guarantee.reviewed', $locked, ['status' => 'pending_approval'], [
                'status' => $locked->status,
                'approved_amount' => $amount,
            ]);
        });

        return response()->json([
            'success' => true,
            'data' => GuaranteeResource::make($this->loadGuarantee($guarantee->refresh()))->resolve($request),
        ]);
    }

    public function activate(Request $request, Guarantee $guarantee): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $guarantee->branch_id);
        if ($guarantee->status === 'active') {
            return response()->json(['success' => true, 'data' => GuaranteeResource::make($this->loadGuarantee($guarantee))->resolve($request)]);
        }
        abort_unless($guarantee->status === 'approved', 409, 'Only an approved guarantee can be activated.');
        abort_unless($guarantee->consent()->exists(), 422, 'Specific guarantee consent is required.');
        abort_unless($guarantee->guarantor()->where('status', 'verified')->exists(), 422, 'The guarantor is no longer verified.');
        abort_unless($guarantee->start_date->lte(today()), 422, 'A future-dated guarantee cannot be activated yet.');
        abort_if($guarantee->expiry_date && $guarantee->expiry_date->lt(today()), 422, 'An expired guarantee cannot be activated.');
        $loan = $guarantee->loan()->firstOrFail();
        abort_unless(in_array($loan->status, ['active', 'overdue'], true), 422, 'The financing contract is no longer eligible.');
        abort_unless(bccomp((string) $guarantee->approved_amount, (string) $loan->cached_outstanding, 2) <= 0, 422, 'Approved coverage exceeds the current contractual obligation.');

        DB::transaction(function () use ($guarantee, $request): void {
            $locked = Guarantee::whereKey($guarantee->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'active') {
                return;
            }
            abort_unless($locked->status === 'approved', 409, 'This guarantee is no longer approved.');
            $locked->update([
                'status' => 'active',
                'activated_by' => $request->user()->id,
                'activated_at' => now(),
            ]);
            AuditLogger::record($request->user(), 'guarantee.activated', $locked, ['status' => 'approved'], ['status' => 'active']);
        });

        return response()->json([
            'success' => true,
            'data' => GuaranteeResource::make($this->loadGuarantee($guarantee->refresh()))->resolve($request),
        ]);
    }

    public function release(Request $request, Guarantee $guarantee): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $guarantee->branch_id);
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
            'evidence' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:10240'],
        ]);
        if ($guarantee->status === 'released') {
            return response()->json(['success' => true, 'data' => GuaranteeResource::make($this->loadGuarantee($guarantee))->resolve($request)]);
        }
        abort_unless($guarantee->status === 'active', 409, 'Only an active guarantee can be released.');
        $loan = $guarantee->loan()->firstOrFail();
        abort_unless($loan->status === 'completed' && bccomp((string) $loan->cached_outstanding, '0', 2) === 0, 422, 'Contractual settlement conditions are not complete.');

        $path = null;
        try {
            $path = $this->storeEncryptedFile($validated['evidence'], 'guarantees/'.$guarantee->organization_id.'/'.$guarantee->id.'/release');
            $released = DB::transaction(function () use ($guarantee, $validated, $request, $path): bool {
                $locked = Guarantee::whereKey($guarantee->id)->lockForUpdate()->firstOrFail();
                if ($locked->status === 'released') {
                    return false;
                }
                abort_unless($locked->status === 'active', 409, 'This guarantee is no longer active.');
                GuaranteeRelease::create([
                    'branch_id' => $locked->branch_id,
                    'guarantee_id' => $locked->id,
                    'reason' => $validated['reason'],
                    'evidence_path' => $path,
                    'released_by' => $request->user()->id,
                    'released_at' => now(),
                ]);
                $locked->update(['status' => 'released', 'released_at' => now()]);
                AuditLogger::record($request->user(), 'guarantee.released', $locked, ['status' => 'active'], ['status' => 'released']);

                return true;
            });
            if (! $released) {
                Storage::disk(config('filesystems.kyc_disk', 'local'))->delete($path);
            }
        } catch (\Throwable $exception) {
            if ($path) {
                Storage::disk(config('filesystems.kyc_disk', 'local'))->delete($path);
            }
            throw $exception;
        }

        return response()->json([
            'success' => true,
            'data' => GuaranteeResource::make($this->loadGuarantee($guarantee->refresh()))->resolve($request),
        ]);
    }

    public function dispute(Request $request, Guarantee $guarantee): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $guarantee->branch_id);
        $validated = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:2000']]);
        if ($guarantee->status === 'under_dispute') {
            return response()->json(['success' => true, 'data' => GuaranteeResource::make($this->loadGuarantee($guarantee))->resolve($request)]);
        }
        abort_unless(in_array($guarantee->status, ['approved', 'active'], true), 409, 'Only an approved or active guarantee can be disputed.');

        DB::transaction(function () use ($guarantee, $validated, $request): void {
            $locked = Guarantee::whereKey($guarantee->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($locked->status, ['approved', 'active'], true), 409, 'This guarantee is no longer eligible for a dispute.');
            GuaranteeDispute::create([
                'branch_id' => $locked->branch_id,
                'guarantee_id' => $locked->id,
                'reason' => $validated['reason'],
                'raised_by' => $request->user()->id,
                'raised_at' => now(),
            ]);
            $oldStatus = $locked->status;
            $locked->update(['status' => 'under_dispute']);
            AuditLogger::record($request->user(), 'guarantee.disputed', $locked, ['status' => $oldStatus], ['status' => 'under_dispute']);
        });

        return response()->json([
            'success' => true,
            'data' => GuaranteeResource::make($this->loadGuarantee($guarantee->refresh()))->resolve($request),
        ]);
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

    private function assertCurrencySupported(Organization $organization, string $currencyCode): void
    {
        $supported = array_map('strtoupper', array_filter(array_merge(
            $organization->supported_currencies ?? [],
            [$organization->primary_currency]
        )));
        abort_unless($supported !== [] && in_array($currencyCode, $supported, true), 422, 'Configure the commitment currency for this organization before proposing a guarantee.');
    }

    private function storeEncryptedFile(UploadedFile $file, string $directory): string
    {
        $contents = file_get_contents($file->getRealPath());
        abort_if($contents === false, 422, 'The evidence file could not be read.');
        $disk = (string) config('filesystems.kyc_disk', 'local');
        $path = $directory.'/'.Str::uuid().'.enc';
        abort_unless(Storage::disk($disk)->put($path, Crypt::encryptString($contents)), 500, 'The encrypted evidence could not be stored.');

        return $path;
    }

    private function loadGuarantee(Guarantee $guarantee): Guarantee
    {
        return $guarantee->load([
            'guarantor', 'customer', 'loan', 'approvals', 'consent', 'release',
        ]);
    }
}
