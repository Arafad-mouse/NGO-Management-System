<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerRegistration;
use App\Models\CustomerRegistrationGuarantor;
use App\Models\CustomerRegistrationReview;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SequenceService;
use App\Support\OrganizationContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CustomerRegistrationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = CustomerRegistration::query()->with(['branch', 'staff'])->latest('submitted_at')->latest();
        if ($request->user()->role === 'staff') {
            $query->where('staff_id', $request->user()->id);
        } elseif ($request->user()->role !== 'admin') {
            $query->where('branch_id', $request->user()->branch_id);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        if ($request->filled('branch_id') && $request->user()->role === 'admin') {
            $query->where('branch_id', $request->query('branch_id'));
        }
        if ($request->filled('search')) {
            $term = $request->query('search');
            $query->where(function ($q) use ($term): void {
                $q->where('registration_code', 'LIKE', "%{$term}%")
                    ->orWhereHas('staff', fn ($staff) => $staff->where('name', 'LIKE', "%{$term}%"));
            });
        }

        $registrations = $query->limit(100)->get();

        return response()->json(['success' => true, 'data' => $registrations->map(fn (CustomerRegistration $registration) => [
            'id' => $registration->id,
            'registration_code' => $registration->registration_code,
            'status' => $registration->status,
            'applicant_name' => $registration->payload['personal']['fullName'] ?? '',
            'customer_type' => $registration->payload['financial']['customerType'] ?? 'individual',
            'branch_name' => $registration->branch?->name,
            'staff_id' => $registration->staff_id,
            'staff_name' => $registration->staff?->name,
            'submitted_at' => $registration->submitted_at,
            'updated_at' => $registration->updated_at,
        ])]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->draftRules());
        $this->authorizeAssignment($request->user(), (int) $validated['payload']['branchId'], (int) $validated['payload']['staffId']);
        $payload = $validated['payload'];
        $guarantors = $payload['guarantors'] ?? [];
        unset($payload['guarantors']);

        $registration = CustomerRegistration::create([
            'registration_code' => 'REG-'.Str::upper(Str::random(10)),
            'branch_id' => $validated['payload']['branchId'],
            'staff_id' => $validated['payload']['staffId'],
            'status' => 'draft',
            'payload' => $payload,
            'documents' => [],
        ]);
        $this->syncGuarantors($registration, $guarantors);
        AuditLogger::record($request->user(), 'customer_registration.draft_created', $registration, null, [
            'registration_code' => $registration->registration_code,
            'branch_id' => $registration->branch_id,
        ]);

        return response()->json(['success' => true, 'data' => $this->registrationData($registration->refresh())], 201);
    }

    public function show(Request $request, CustomerRegistration $customerRegistration): JsonResponse
    {
        $this->authorizeRegistration($request->user(), $customerRegistration);

        return response()->json(['success' => true, 'data' => $this->registrationData($customerRegistration)]);
    }

    public function update(Request $request, CustomerRegistration $customerRegistration): JsonResponse
    {
        $this->authorizeRegistration($request->user(), $customerRegistration);
        abort_unless(in_array($customerRegistration->status, ['draft', 'requires_additional_information'], true), 409, 'This registration cannot be edited.');
        $validated = $request->validate($this->draftRules());
        $this->authorizeAssignment($request->user(), (int) $validated['payload']['branchId'], (int) $validated['payload']['staffId']);
        $payload = $validated['payload'];
        $guarantors = $payload['guarantors'] ?? [];
        unset($payload['guarantors']);
        $customerRegistration->update([
            'branch_id' => $validated['payload']['branchId'],
            'staff_id' => $validated['payload']['staffId'],
            'payload' => $payload,
        ]);
        $this->syncGuarantors($customerRegistration, $guarantors);
        AuditLogger::record($request->user(), 'customer_registration.draft_updated', $customerRegistration, null, [
            'registration_code' => $customerRegistration->registration_code,
            'guarantor_count' => count($guarantors),
        ]);

        return response()->json(['success' => true, 'data' => $this->registrationData($customerRegistration->refresh())]);
    }

    public function submit(Request $request, CustomerRegistration $customerRegistration): JsonResponse
    {
        $this->authorizeRegistration($request->user(), $customerRegistration);
        abort_unless(in_array($customerRegistration->status, ['draft', 'requires_additional_information'], true), 409, 'This registration cannot be submitted.');
        validator($customerRegistration->payload, [
            'personal.fullName' => ['required', 'string', 'min:3', 'max:100'],
            'personal.phone' => ['required', 'string', 'regex:/^\+\d{7,15}$/', 'max:30'],
            'personal.gender' => ['nullable', Rule::in(['Female', 'Male', 'Other', 'Prefer not to say'])],
            'address.country' => ['required', 'string', 'max:80'],
            'address.region' => ['required', 'string', 'max:100'],
            'address.district' => ['required', 'string', 'max:100'],
            'financial.customerType' => ['required', Rule::in(['individual', 'business'])],
            'financial.employmentStatus' => ['required_if:financial.customerType,individual', 'nullable', 'string', 'max:50'],
            'financial.occupation' => ['required_if:financial.customerType,individual', 'nullable', 'string', 'max:100'],
            'financial.businessName' => ['required_if:financial.customerType,business', 'nullable', 'string', 'max:150'],
            'financial.businessType' => ['required_if:financial.customerType,business', 'nullable', 'string', 'max:100'],
            'financial.businessSector' => ['required_if:financial.customerType,business', 'nullable', 'string', 'max:100'],
            'financial.businessAddress' => ['required_if:financial.customerType,business', 'nullable', 'string', 'max:255'],
            'financial.businessPhone' => ['nullable', 'string', 'max:30'],
            'financial.businessEmail' => ['nullable', 'email', 'max:150'],
            'financial.registrationNumber' => ['nullable', 'string', 'max:100'],
            'financial.monthlyIncome' => ['nullable', 'numeric', 'min:0'],
            'financial.monthlyExpenses' => ['nullable', 'numeric', 'min:0'],
            'financial.requestedAmount' => ['nullable', 'numeric', 'min:0'],
            'financial.purpose' => ['required', 'string', 'max:100'],
            'financial.product' => ['required', Rule::in(['Murabaha', 'Ijara', 'Musharaka'])],
            'identity.type' => ['nullable', 'string', 'max:100'],
            'identity.number' => ['nullable', 'string', 'max:100'],
            'identity.alternativeMethod' => ['required_without:identity.number', 'nullable', 'string', 'max:255'],
            'consent.accurate' => ['accepted'],
            'consent.dataProcessing' => ['accepted'],
        ])->validate();
        foreach ($customerRegistration->guarantors as $guarantor) {
            validator($guarantor->payload, [
                'fullName' => ['required', 'string', 'max:150'],
                'phone' => ['required', 'string', 'regex:/^\+\d{7,15}$/', 'max:30'],
                'consent' => ['accepted'],
            ])->validate();
        }

        $customerRegistration->update([
            'status' => 'pending_verification',
            'submitted_at' => now(),
            'reviewed_by' => null,
            'reviewed_at' => null,
            'review_notes' => null,
        ]);
        AuditLogger::record($request->user(), 'customer_registration.submitted', $customerRegistration, null, [
            'registration_code' => $customerRegistration->registration_code,
            'status' => $customerRegistration->status,
        ]);

        return response()->json(['success' => true, 'data' => $this->registrationData($customerRegistration->refresh())]);
    }

    public function review(Request $request, CustomerRegistration $customerRegistration): JsonResponse
    {
        $this->authorizeRegistration($request->user(), $customerRegistration);
        abort_unless($customerRegistration->status === 'pending_verification', 409, 'Registration is not awaiting review.');
        abort_unless($customerRegistration->staff_id !== $request->user()->id, 403, 'The registering officer cannot review their own case.');
        $validated = $request->validate([
            'status' => ['required', Rule::in(['verified', 'rejected', 'requires_additional_information'])],
            'reviewNotes' => ['nullable', 'string', 'max:2000'],
        ]);
        if ($validated['status'] === 'verified') {
            $organizationId = app(OrganizationContext::class)->id();
            validator($customerRegistration->payload, [
                'personal.phone' => ['required', 'string', 'max:30', Rule::unique('customers', 'phone')->where('organization_id', $organizationId)],
                'identity.number' => ['nullable', 'string', 'max:30', Rule::unique('customers', 'nid')->where('organization_id', $organizationId)],
            ])->validate();
        }

        DB::transaction(function () use ($customerRegistration, $request, $validated): void {
            if ($validated['status'] === 'verified') {
                $payload = $customerRegistration->payload;
                $customer = Customer::create([
                    'customer_code' => 'CUS-'.str_pad((string) SequenceService::next('customer_code'), 4, '0', STR_PAD_LEFT),
                    'name' => $payload['personal']['fullName'],
                    'name_bn' => $payload['personal']['somaliName'] ?? null,
                    'phone' => $payload['personal']['phone'],
                    'alternate_phone' => $payload['personal']['alternatePhone'] ?? null,
                    'nid' => filled($payload['identity']['number'] ?? null) ? $payload['identity']['number'] : null,
                    'address' => implode(', ', array_filter([
                        $payload['address']['neighborhood'] ?? null,
                        $payload['address']['district'] ?? null,
                        $payload['address']['region'] ?? null,
                        $payload['address']['country'] ?? null,
                    ])),
                    'branch_id' => $customerRegistration->branch_id,
                    'staff_id' => $customerRegistration->staff_id,
                    'status' => 'active',
                    'kyc_status' => 'verified',
                    'customer_type' => $payload['financial']['customerType'] ?? 'individual',
                    'occupation' => $payload['financial']['occupation'] ?? null,
                    'registered_at' => now(),
                ]);
                $customerRegistration->customer()->associate($customer);
                AuditLogger::record($request->user(), 'customer.kyc_verified', $customer, null, [
                    'customer_code' => $customer->customer_code,
                    'registration_code' => $customerRegistration->registration_code,
                ]);
            }
            CustomerRegistrationReview::create([
                'customer_registration_id' => $customerRegistration->id,
                'from_status' => 'pending_verification',
                'to_status' => $validated['status'],
                'review_notes' => $validated['reviewNotes'] ?? null,
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ]);
            $customerRegistration->update([
                'status' => $validated['status'],
                'review_notes' => $validated['reviewNotes'] ?? null,
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ]);
            AuditLogger::record($request->user(), 'customer_registration.reviewed', $customerRegistration, null, [
                'registration_code' => $customerRegistration->registration_code,
                'status' => $validated['status'],
            ]);
        });

        return response()->json(['success' => true, 'data' => $this->registrationData($customerRegistration->refresh())]);
    }

    public function reviewGuarantor(Request $request, CustomerRegistration $customerRegistration, CustomerRegistrationGuarantor $guarantor): JsonResponse
    {
        $this->authorizeRegistration($request->user(), $customerRegistration);
        abort_unless($customerRegistration->staff_id !== $request->user()->id, 403, 'The registering officer cannot review their own case.');
        abort_unless(in_array($customerRegistration->status, ['pending_verification', 'verified'], true), 409, 'The registration must be submitted before guarantor review.');
        abort_unless(
            $customerRegistration->guarantors()->whereKey($guarantor->id)->exists(),
            404
        );
        $validated = $request->validate([
            'status' => ['required', Rule::in(['verified', 'rejected', 'requires_additional_information'])],
            'reviewNotes' => ['nullable', 'string', 'max:2000'],
        ]);
        $old = ['status' => $guarantor->status];
        $guarantor->update([
            'status' => $validated['status'],
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
        ]);
        AuditLogger::record($request->user(), 'customer_guarantor.reviewed', $guarantor, $old, [
            'status' => $validated['status'],
            'review_notes' => $validated['reviewNotes'] ?? null,
        ]);

        return response()->json(['success' => true, 'data' => [
            'id' => $guarantor->id,
            'status' => $guarantor->status,
            'reviewed_at' => $guarantor->reviewed_at,
        ]]);
    }

    public function uploadDocument(Request $request, CustomerRegistration $customerRegistration): JsonResponse
    {
        $this->authorizeRegistration($request->user(), $customerRegistration);
        abort_unless(in_array($customerRegistration->status, ['draft', 'requires_additional_information'], true), 409, 'Documents can only be added before verification.');
        $validated = $request->validate([
            'key' => ['required', 'string', 'regex:/^[a-zA-Z0-9_-]{2,60}$/'],
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:10240'],
        ]);
        $documents = $customerRegistration->documents ?? [];
        $disk = Storage::disk(config('filesystems.kyc_disk'));
        $oldPath = $documents[$validated['key']]['path'] ?? null;
        $path = 'kyc/'.$customerRegistration->id.'/'.Str::uuid().'.enc';
        $contents = file_get_contents($validated['file']->getRealPath());
        abort_if($contents === false, 422, 'The uploaded document could not be read.');
        $disk->put($path, Crypt::encryptString($contents));
        $documents[$validated['key']] = [
            'path' => $path,
            'name' => basename($validated['file']->getClientOriginalName()),
            'mime' => $validated['file']->getMimeType(),
        ];
        $customerRegistration->update(['documents' => $documents]);
        if ($oldPath) {
            $disk->delete($oldPath);
        }
        AuditLogger::record($request->user(), 'customer_registration.document_uploaded', $customerRegistration, null, [
            'registration_code' => $customerRegistration->registration_code,
            'document_key' => $validated['key'],
        ]);

        return response()->json(['success' => true, 'data' => ['key' => $validated['key'], 'name' => $documents[$validated['key']]['name']]]);
    }

    public function downloadDocument(Request $request, CustomerRegistration $customerRegistration, string $key): StreamedResponse
    {
        $this->authorizeRegistration($request->user(), $customerRegistration);
        abort_unless($customerRegistration->status !== 'draft', 404);
        $document = $customerRegistration->documents[$key] ?? null;
        $disk = Storage::disk(config('filesystems.kyc_disk'));
        abort_unless($document && $disk->exists($document['path']), 404);

        $content = Crypt::decryptString($disk->get($document['path']));

        return response()->streamDownload(
            static fn () => print ($content),
            basename($document['name']),
            ['Content-Type' => $document['mime'], 'X-Content-Type-Options' => 'nosniff']
        );
    }

    private function authorizeAssignment(User $user, int $branchId, int $staffId): void
    {
        Gate::authorize('create', [Customer::class, $branchId]);
        abort_unless($user->role !== 'staff' || $staffId === $user->id, 403);
        $organizationId = app(OrganizationContext::class)->id();
        abort_unless($organizationId !== null, 403);
        abort_unless(User::query()
            ->whereKey($staffId)
            ->where('status', 'active')
            ->whereHas('organizationMemberships', fn ($membership) => $membership
                ->where('organization_id', $organizationId)
                ->where(fn ($membershipBranch) => $membershipBranch->where('branch_id', $branchId)->orWhereNull('branch_id'))
                ->where('status', 'active')
                ->whereIn('application_role', ['owner', 'admin', 'manager', 'staff']))
            ->exists(), 422, 'Assigned staff must be active in the selected branch.');
    }

    private function draftRules(): array
    {
        return [
            'payload' => ['required', 'array'],
            'payload.branchId' => [
                'required',
                'integer',
                Rule::exists('branches', 'id')->where(
                    'organization_id',
                    app(OrganizationContext::class)->id()
                ),
            ],
            'payload.staffId' => ['required', 'integer', 'exists:users,id'],
            'payload.personal' => ['required', 'array'],
            'payload.personal.*' => ['nullable', 'string', 'max:255'],
            'payload.address' => ['required', 'array'],
            'payload.address.*' => ['nullable', 'string', 'max:1000'],
            'payload.identity' => ['required', 'array'],
            'payload.identity.*' => ['nullable', 'string', 'max:255'],
            'payload.financial' => ['required', 'array'],
            'payload.financial.*' => ['nullable', 'string', 'max:255'],
            'payload.consent' => ['required', 'array'],
            'payload.consent.accurate' => ['boolean'],
            'payload.consent.dataProcessing' => ['boolean'],
            'payload.consent.signatureName' => ['nullable', 'string', 'max:150'],
            'payload.guarantors' => ['sometimes', 'array', 'max:5'],
            'payload.guarantors.*' => ['required', 'array'],
            'payload.guarantors.*.fullName' => ['nullable', 'string', 'max:150'],
            'payload.guarantors.*.relationship' => ['nullable', 'string', 'max:100'],
            'payload.guarantors.*.phone' => ['nullable', 'string', 'max:30'],
            'payload.guarantors.*.identificationNumber' => ['nullable', 'string', 'max:100'],
            'payload.guarantors.*.id' => ['nullable', 'integer'],
            'payload.guarantors.*.verificationStatus' => ['nullable', 'string'],
            'payload.guarantors.*.address' => ['nullable', 'string', 'max:1000'],
            'payload.guarantors.*.consent' => ['boolean'],
        ];
    }

    private function authorizeRegistration(User $user, CustomerRegistration $registration): void
    {
        abort_unless(
            $user->role === 'admin'
                || ($user->role === 'manager' && $user->branch_id === $registration->branch_id)
                || ($user->role === 'staff' && $user->id === $registration->staff_id),
            403
        );
    }

    private function syncGuarantors(CustomerRegistration $registration, array $guarantors): void
    {
        $existingGuarantors = $registration->guarantors()->get()->keyBy('id');
        $retainedIds = [];

        foreach ($guarantors as $guarantor) {
            $id = $guarantor['id'] ?? null;
            unset($guarantor['id'], $guarantor['verificationStatus']);
            $existing = $id ? $existingGuarantors->get($id) : null;
            if ($existing) {
                $updates = ['payload' => $guarantor];
                if ($existing->payload !== $guarantor) {
                    $updates += ['status' => 'pending_verification', 'reviewed_by' => null, 'reviewed_at' => null];
                }
                $existing->update($updates);
                $retainedIds[] = $existing->id;

                continue;
            }

            $created = $registration->guarantors()->create([
                'status' => 'pending_verification',
                'payload' => $guarantor,
            ]);
            $retainedIds[] = $created->id;
        }

        $registration->guarantors()->whereNotIn('id', $retainedIds)->delete();
    }

    private function registrationData(CustomerRegistration $registration): array
    {
        $payload = $registration->payload;
        $payload['guarantors'] = $registration->guarantors->map(fn (CustomerRegistrationGuarantor $guarantor) => [
            ...$guarantor->payload,
            'id' => $guarantor->id,
            'verificationStatus' => $guarantor->status,
        ])->values()->all();

        return [
            'id' => $registration->id,
            'registration_code' => $registration->registration_code,
            'branch_id' => $registration->branch_id,
            'staff_id' => $registration->staff_id,
            'customer_id' => $registration->customer_id,
            'status' => $registration->status,
            'payload' => $payload,
            'documents' => collect($registration->documents ?? [])->map(fn (array $document, string $key) => [
                'key' => $key,
                'name' => $document['name'],
                'mime' => $document['mime'],
            ])->values(),
            'review_notes' => $registration->review_notes,
            'submitted_at' => $registration->submitted_at,
            'reviewed_at' => $registration->reviewed_at,
            'reviews' => $registration->reviews->map(fn (CustomerRegistrationReview $review) => [
                'id' => $review->id,
                'from_status' => $review->from_status,
                'to_status' => $review->to_status,
                'review_notes' => $review->review_notes,
                'reviewer_name' => $review->reviewer?->name,
                'reviewed_at' => $review->reviewed_at,
            ])->values(),
        ];
    }
}
