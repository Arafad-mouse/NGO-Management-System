<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\GuarantorResource;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Guarantee;
use App\Models\Guarantor;
use App\Models\GuarantorAssessment;
use App\Models\GuarantorConsent;
use App\Models\GuarantorDocument;
use App\Services\AuditLogger;
use App\Services\GuarantorExposureService;
use App\Support\OrganizationContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class GuarantorController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'branch_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in([
                'draft', 'pending_verification', 'verified', 'rejected',
                'requires_additional_information', 'inactive',
            ])],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = Guarantor::query()
            ->with('guarantees.customer')
            ->withCount(['guarantees as active_guarantees_count' => fn (Builder $query) => $query->where('status', 'active')])
            ->latest('id');
        $this->applyBranchScope($query, $request);

        if (! empty($validated['branch_id'])) {
            $this->assertBranchAccess($request, (int) $validated['branch_id']);
            $query->where('branch_id', $validated['branch_id']);
        }
        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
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
                ->where('full_name', 'like', "%{$term}%")
                ->orWhere('phone', 'like', "%{$term}%")
                ->orWhere('reference', 'like', "%{$term}%"));
        }

        $paginator = $query->paginate($validated['per_page'] ?? 25);
        $this->attachExposure($paginator->getCollection());

        return response()->json([
            'success' => true,
            'data' => GuarantorResource::collection($paginator->getCollection())->resolve($request),
            'meta' => [
                'currentPage' => $paginator->currentPage(),
                'lastPage' => $paginator->lastPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function summary(Request $request): JsonResponse
    {
        $query = Guarantor::query();
        $this->applyBranchScope($query, $request);
        $guarantorIds = (clone $query)->select('id')->getQuery();
        $guarantees = Guarantee::query()->whereIn('guarantor_id', $guarantorIds);

        $exposurePolicy = app(GuarantorExposureService::class)->limits();
        $exposure = (clone $guarantees)
            ->where('status', 'active')
            ->select('currency_code')
            ->selectRaw('SUM(approved_amount) as amount')
            ->groupBy('currency_code')
            ->get()
            ->map(fn (Guarantee $row) => [
                'currencyCode' => $row->currency_code,
                'amount' => (string) $row->amount,
            ])->values();

        return response()->json([
            'success' => true,
            'data' => [
                'registeredProfiles' => (clone $query)->count(),
                'pendingVerification' => (clone $query)->where('status', 'pending_verification')->count(),
                'activeGuarantees' => (clone $guarantees)->where('status', 'active')->count(),
                'pendingGuarantees' => (clone $guarantees)->where('status', 'pending_approval')->count(),
                'activeExposureByCurrency' => $exposure,
                'capacityPolicyConfigured' => $exposurePolicy !== [],
                'guaranteeExposureLimits' => collect($exposurePolicy)->map(fn ($amount, $currency) => [
                    'currencyCode' => $currency,
                    'amount' => (string) $amount,
                ])->values(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->profileRules());
        $this->assertBranchAccess($request, (int) $validated['branch_id']);
        $financial = $validated['financial_assessment'] ?? null;
        $payload = Arr::only($validated, $this->payloadKeys());
        $user = $request->user();

        $guarantor = DB::transaction(function () use ($validated, $payload, $financial, $user): Guarantor {
            $guarantor = Guarantor::create([
                'branch_id' => $validated['branch_id'],
                'reference' => 'GTR-'.Str::upper(Str::random(10)),
                'full_name' => $validated['full_name'],
                'phone' => $validated['phone'],
                'alternate_phone' => $validated['alternate_phone'] ?? null,
                'email' => $validated['email'] ?? null,
                'status' => 'draft',
                'payload' => $payload,
                'created_by' => $user->id,
            ]);
            $this->saveDraftAssessment($guarantor, $financial, $user->id);
            AuditLogger::record($user, 'guarantor.draft_created', $guarantor, null, [
                'reference' => $guarantor->reference,
                'branch_id' => $guarantor->branch_id,
            ]);

            return $guarantor;
        });

        return response()->json([
            'success' => true,
            'data' => GuarantorResource::make($this->loadProfile($guarantor))->resolve($request),
        ], Response::HTTP_CREATED);
    }

    public function show(Request $request, Guarantor $guarantor): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $guarantor->branch_id);

        return response()->json([
            'success' => true,
            'data' => GuarantorResource::make($this->loadProfile($guarantor, true))->resolve($request),
        ]);
    }

    public function update(Request $request, Guarantor $guarantor): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $guarantor->branch_id);
        abort_unless(in_array($guarantor->status, ['draft', 'requires_additional_information'], true), 409, 'Only a draft or returned profile can be edited.');

        $validated = $request->validate($this->profileRules(false));
        $branchId = (int) ($validated['branch_id'] ?? $guarantor->branch_id);
        $this->assertBranchAccess($request, $branchId);
        $financial = $validated['financial_assessment'] ?? null;
        $payload = array_merge($guarantor->payload ?? [], Arr::only($validated, $this->payloadKeys()));

        DB::transaction(function () use ($guarantor, $validated, $payload, $financial, $request): void {
            $old = ['status' => $guarantor->status, 'branch_id' => $guarantor->branch_id];
            $guarantor->update([
                'branch_id' => $validated['branch_id'] ?? $guarantor->branch_id,
                'full_name' => $validated['full_name'] ?? $guarantor->full_name,
                'phone' => $validated['phone'] ?? $guarantor->phone,
                'alternate_phone' => $validated['alternate_phone'] ?? $guarantor->alternate_phone,
                'email' => $validated['email'] ?? $guarantor->email,
                'payload' => $payload,
            ]);
            $this->saveDraftAssessment($guarantor, $financial, $request->user()->id);
            AuditLogger::record($request->user(), 'guarantor.draft_updated', $guarantor, $old, [
                'branch_id' => $guarantor->branch_id,
            ]);
        });

        return response()->json([
            'success' => true,
            'data' => GuarantorResource::make($this->loadProfile($guarantor->refresh(), true))->resolve($request),
        ]);
    }

    public function submit(Request $request, Guarantor $guarantor): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $guarantor->branch_id);
        abort_unless(in_array($guarantor->status, ['draft', 'requires_additional_information'], true), 409, 'This profile cannot be submitted.');
        $validated = $request->validate([
            'kyc_consent_confirmed' => ['accepted'],
            'kyc_consent_method' => ['required', Rule::in(['in_person', 'digital', 'written'])],
            'kyc_consent_version' => ['required', 'string', 'max:100'],
            'kyc_consent_name' => ['required', 'string', 'max:150'],
        ]);

        $assessment = $guarantor->assessments()->where('status', 'draft')->latest('version')->first();
        abort_unless($assessment && filled($assessment->payload['monthly_income'] ?? null), 422, 'A draft financial assessment with monthly income is required before submission.');
        if ($validated['kyc_consent_method'] === 'written') {
            abort_unless($guarantor->documents()->where('document_type', 'kyc_consent')->exists(), 422, 'Written KYC consent evidence is required.');
        }

        DB::transaction(function () use ($guarantor, $validated, $request, $assessment): void {
            $guarantor->update([
                'status' => 'pending_verification',
                'submitted_by' => $request->user()->id,
                'submitted_at' => now(),
                'reviewed_by' => null,
                'reviewed_at' => null,
                'review_notes' => null,
            ]);
            $assessment->update(['status' => 'pending_review']);
            GuarantorConsent::create([
                'branch_id' => $guarantor->branch_id,
                'guarantor_id' => $guarantor->id,
                'consent_type' => 'kyc_verification',
                'terms_version' => $validated['kyc_consent_version'],
                'method' => $validated['kyc_consent_method'],
                'consented_name' => $validated['kyc_consent_name'],
                'evidence_path' => $validated['kyc_consent_method'] === 'written'
                    ? $guarantor->documents()->where('document_type', 'kyc_consent')->latest('id')->value('storage_path')
                    : null,
                'captured_by' => $request->user()->id,
                'consented_at' => now(),
            ]);
            AuditLogger::record($request->user(), 'guarantor.submitted', $guarantor, null, [
                'reference' => $guarantor->reference,
                'status' => $guarantor->status,
            ]);
        });

        return response()->json([
            'success' => true,
            'data' => GuarantorResource::make($this->loadProfile($guarantor->refresh(), true))->resolve($request),
        ]);
    }

    public function review(Request $request, Guarantor $guarantor): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $guarantor->branch_id);
        abort_unless($guarantor->status === 'pending_verification', 409, 'The guarantor is not awaiting verification.');
        abort_unless((int) $guarantor->submitted_by !== (int) $request->user()->id, 403, 'The submitting user cannot verify their own profile.');
        $validated = $request->validate([
            'status' => ['required', Rule::in(['verified', 'rejected', 'requires_additional_information'])],
            'review_notes' => ['nullable', 'string', 'max:2000'],
        ]);
        if ($validated['status'] === 'verified') {
            abort_unless(
                filled($guarantor->payload['identity_number'] ?? null)
                || filled($guarantor->payload['identity_alternative_method'] ?? null),
                422,
                'Identity evidence or an alternative verification method is required.'
            );
        }

        DB::transaction(function () use ($guarantor, $validated, $request): void {
            $old = ['status' => $guarantor->status];
            $guarantor->update([
                'status' => $validated['status'],
                'review_notes' => $validated['review_notes'] ?? null,
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ]);
            AuditLogger::record($request->user(), 'guarantor.verified', $guarantor, $old, [
                'status' => $guarantor->status,
                'review_notes' => $guarantor->review_notes,
            ]);
        });

        return response()->json([
            'success' => true,
            'data' => GuarantorResource::make($this->loadProfile($guarantor->refresh(), true))->resolve($request),
        ]);
    }

    public function uploadDocument(Request $request, Guarantor $guarantor): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $guarantor->branch_id);
        abort_unless(in_array($guarantor->status, ['draft', 'requires_additional_information'], true), 409, 'Documents can only be added before KYC verification.');
        $validated = $request->validate([
            'document_type' => ['required', Rule::in(['profile_photo', 'identity_front', 'identity_back', 'income_evidence', 'kyc_consent', 'supporting'])],
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
        ]);

        $file = $validated['file'];
        $contents = file_get_contents($file->getRealPath());
        abort_if($contents === false, 422, 'The uploaded document could not be read.');
        $diskName = (string) config('filesystems.kyc_disk', 'local');
        $path = 'guarantors/'.$guarantor->organization_id.'/'.$guarantor->id.'/'.Str::uuid().'.enc';
        abort_unless(Storage::disk($diskName)->put($path, Crypt::encryptString($contents)), 500, 'The encrypted document could not be stored.');

        try {
            $document = GuarantorDocument::create([
                'branch_id' => $guarantor->branch_id,
                'guarantor_id' => $guarantor->id,
                'uploaded_by' => $request->user()->id,
                'document_type' => $validated['document_type'],
                'original_name' => basename($file->getClientOriginalName()),
                'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                'file_size' => $file->getSize(),
                'storage_disk' => $diskName,
                'storage_path' => $path,
                'status' => 'pending_review',
            ]);
        } catch (\Throwable $exception) {
            Storage::disk($diskName)->delete($path);
            throw $exception;
        }

        AuditLogger::record($request->user(), 'guarantor.document_uploaded', $document, null, [
            'guarantor_id' => $guarantor->id,
            'document_type' => $document->document_type,
        ]);

        return response()->json([
            'success' => true,
            'data' => GuarantorResource::make($this->loadProfile($guarantor->fresh(), true))->resolve($request),
        ], Response::HTTP_CREATED);
    }

    public function downloadDocument(Request $request, Guarantor $guarantor, GuarantorDocument $document): Response
    {
        $this->assertBranchAccess($request, (int) $guarantor->branch_id);
        abort_unless((int) $document->guarantor_id === (int) $guarantor->id, 404);
        $ciphertext = Storage::disk($document->storage_disk)->get($document->storage_path);
        abort_unless(is_string($ciphertext), 404, 'Document not found.');
        $contents = Crypt::decryptString($ciphertext);

        AuditLogger::record($request->user(), 'guarantor.document_accessed', $document, null, [
            'guarantor_id' => $guarantor->id,
            'document_type' => $document->document_type,
        ]);

        return response($contents, 200, [
            'Content-Type' => $document->mime_type,
            'Content-Disposition' => 'inline; filename="'.str_replace('"', '', $document->original_name).'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function storeAssessment(Request $request, Guarantor $guarantor): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $guarantor->branch_id);
        abort_unless($guarantor->status === 'verified', 409, 'A verified guarantor profile is required for assessment.');
        $validated = $request->validate([
            'currency_code' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
            'monthly_income' => ['required', 'numeric', 'min:0', 'max:9999999999999.99'],
            'additional_income' => ['nullable', 'numeric', 'min:0', 'max:9999999999999.99'],
            'existing_obligations' => ['nullable', 'numeric', 'min:0', 'max:9999999999999.99'],
            'employment_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $assessment = DB::transaction(function () use ($guarantor, $validated, $request): GuarantorAssessment {
            $locked = Guarantor::whereKey($guarantor->id)->lockForUpdate()->firstOrFail();
            $version = ((int) $locked->assessments()->max('version')) + 1;
            $assessment = GuarantorAssessment::create([
                'branch_id' => $locked->branch_id,
                'guarantor_id' => $locked->id,
                'version' => $version,
                'currency_code' => $validated['currency_code'],
                'payload' => Arr::only($validated, ['monthly_income', 'additional_income', 'existing_obligations', 'employment_notes']),
                'status' => 'pending_review',
                'submitted_by' => $request->user()->id,
            ]);
            AuditLogger::record($request->user(), 'guarantor.assessment_submitted', $assessment, null, [
                'guarantor_id' => $locked->id,
                'version' => $version,
                'currency_code' => $assessment->currency_code,
            ]);

            return $assessment;
        });

        return response()->json(['success' => true, 'data' => [
            'id' => (string) $assessment->id,
            'version' => $assessment->version,
            'status' => $assessment->status,
        ]], Response::HTTP_CREATED);
    }

    public function reviewAssessment(Request $request, Guarantor $guarantor, GuarantorAssessment $assessment): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $guarantor->branch_id);
        abort_unless((int) $assessment->guarantor_id === (int) $guarantor->id, 404);
        abort_unless($assessment->status === 'pending_review', 409, 'This assessment is not awaiting review.');
        abort_unless((int) $assessment->submitted_by !== (int) $request->user()->id, 403, 'The submitting user cannot review their own assessment.');
        $validated = $request->validate([
            'status' => ['required', Rule::in(['verified', 'rejected'])],
            'review_notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $old = ['status' => $assessment->status];
        $assessment->update([
            'status' => $validated['status'],
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
            'review_notes' => $validated['review_notes'] ?? null,
        ]);
        AuditLogger::record($request->user(), 'guarantor.assessment_reviewed', $assessment, $old, [
            'status' => $assessment->status,
            'version' => $assessment->version,
        ]);

        return response()->json(['success' => true, 'data' => [
            'id' => (string) $assessment->id,
            'status' => $assessment->status,
            'reviewedAt' => $assessment->reviewed_at?->toIso8601String(),
        ]]);
    }

    public function deactivate(Request $request, Guarantor $guarantor): JsonResponse
    {
        $this->assertBranchAccess($request, (int) $guarantor->branch_id);
        abort_unless($guarantor->status === 'verified', 409, 'Only a verified profile can be deactivated.');
        abort_if(
            $guarantor->guarantees()->whereIn('status', ['pending_approval', 'approved', 'active', 'under_dispute'])->exists(),
            409,
            'A guarantor with pending or active commitments cannot be deactivated.'
        );

        $old = ['status' => $guarantor->status];
        $guarantor->update(['status' => 'inactive']);
        AuditLogger::record($request->user(), 'guarantor.deactivated', $guarantor, $old, ['status' => 'inactive']);

        return response()->json([
            'success' => true,
            'data' => GuarantorResource::make($this->loadProfile($guarantor->refresh(), true))->resolve($request),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function profileRules(bool $creating = true): array
    {
        $organizationId = app(OrganizationContext::class)->id();
        $required = $creating ? 'required' : 'sometimes';

        return [
            'branch_id' => [$required, 'integer', Rule::exists('branches', 'id')->where('organization_id', $organizationId)],
            'full_name' => [$required, 'string', 'min:3', 'max:150'],
            'phone' => [$required, 'string', 'regex:/^\+\d{7,15}$/', 'max:30'],
            'alternate_phone' => ['nullable', 'string', 'regex:/^\+\d{7,15}$/', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'somali_name' => ['nullable', 'string', 'max:150'],
            'gender' => ['nullable', Rule::in(['female', 'male', 'other', 'prefer_not_to_say', 'Female', 'Male', 'Other', 'Prefer not to say'])],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'marital_status' => ['nullable', 'string', 'max:40'],
            'nationality' => ['nullable', 'string', 'max:80'],
            'country' => ['nullable', 'string', 'max:80'],
            'region' => ['nullable', 'string', 'max:100'],
            'district' => ['nullable', 'string', 'max:100'],
            'neighborhood' => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:1000'],
            'landmark' => ['nullable', 'string', 'max:255'],
            'identity_type' => ['nullable', 'string', 'max:80'],
            'identity_number' => ['nullable', 'string', 'max:100'],
            'identity_issuer' => ['nullable', 'string', 'max:150'],
            'identity_issued_at' => ['nullable', 'date'],
            'identity_expires_at' => ['nullable', 'date', 'after_or_equal:identity_issued_at'],
            'identity_alternative_method' => ['nullable', 'string', 'max:255'],
            'occupation' => ['nullable', 'string', 'max:120'],
            'employer_or_business' => ['nullable', 'string', 'max:150'],
            'business_sector' => ['nullable', 'string', 'max:100'],
            'employment_status' => ['nullable', 'string', 'max:60'],
            'financial_assessment' => ['sometimes', 'array'],
            'financial_assessment.currency_code' => ['required_with:financial_assessment', 'string', 'regex:/^[A-Z]{3}$/'],
            'financial_assessment.monthly_income' => ['nullable', 'numeric', 'min:0', 'max:9999999999999.99'],
            'financial_assessment.additional_income' => ['nullable', 'numeric', 'min:0', 'max:9999999999999.99'],
            'financial_assessment.existing_obligations' => ['nullable', 'numeric', 'min:0', 'max:9999999999999.99'],
        ];
    }

    /**
     * @return list<string>
     */
    private function payloadKeys(): array
    {
        return [
            'somali_name', 'gender', 'date_of_birth', 'marital_status', 'nationality',
            'country', 'region', 'district', 'neighborhood', 'address', 'landmark',
            'identity_type', 'identity_number', 'identity_issuer', 'identity_issued_at',
            'identity_expires_at', 'identity_alternative_method', 'occupation',
            'employer_or_business', 'business_sector', 'employment_status',
        ];
    }

    /**
     * @param  array<string, mixed>|null  $financial
     */
    private function saveDraftAssessment(Guarantor $guarantor, ?array $financial, int $actorId): void
    {
        if (! is_array($financial) || ! filled($financial['monthly_income'] ?? null)) {
            return;
        }

        $draft = $guarantor->assessments()->where('status', 'draft')->latest('version')->first();
        if ($draft) {
            $draft->update([
                'currency_code' => $financial['currency_code'],
                'payload' => Arr::only($financial, ['monthly_income', 'additional_income', 'existing_obligations']),
                'submitted_by' => $actorId,
            ]);

            return;
        }

        $version = ((int) $guarantor->assessments()->max('version')) + 1;
        GuarantorAssessment::create([
            'branch_id' => $guarantor->branch_id,
            'guarantor_id' => $guarantor->id,
            'version' => $version,
            'currency_code' => $financial['currency_code'],
            'payload' => Arr::only($financial, ['monthly_income', 'additional_income', 'existing_obligations']),
            'status' => 'draft',
            'submitted_by' => $actorId,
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

    /**
     * @param  Collection<int, Guarantor>  $guarantors
     */
    private function attachExposure(Collection $guarantors): void
    {
        if ($guarantors->isEmpty()) {
            return;
        }

        $rows = Guarantee::query()
            ->whereIn('guarantor_id', $guarantors->map->getKey())
            ->where('status', 'active')
            ->select('guarantor_id', 'currency_code')
            ->selectRaw('SUM(approved_amount) as amount')
            ->groupBy('guarantor_id', 'currency_code')
            ->get();
        $grouped = $rows->groupBy('guarantor_id');

        foreach ($guarantors as $guarantor) {
            $guarantor->setAttribute('active_exposure_by_currency', ($grouped->get($guarantor->id) ?? collect())
                ->map(fn (Guarantee $row) => [
                    'currencyCode' => $row->currency_code,
                    'amount' => (string) $row->amount,
                ])->values()->all());
        }
    }

    private function loadProfile(Guarantor $guarantor, bool $withPrivate = false): Guarantor
    {
        $guarantor->loadCount(['guarantees as active_guarantees_count' => fn (Builder $query) => $query->where('status', 'active')]);
        $guarantor->load(['guarantees.customer', 'documents']);
        $this->attachExposure(collect([$guarantor]));

        if ($withPrivate) {
            $guarantor->load(['assessments']);
            $guarantor->setAttribute('activity', AuditLog::query()
                ->where('entity_type', Guarantor::class)
                ->where('entity_id', $guarantor->id)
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

        return $guarantor;
    }
}
