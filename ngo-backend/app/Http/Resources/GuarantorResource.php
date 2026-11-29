<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GuarantorResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $payload = $this->payload ?? [];
        $identityNumber = (string) ($payload['identity_number'] ?? '');

        return [
            'id' => (string) $this->id,
            'reference' => $this->reference,
            'branchId' => (string) $this->branch_id,
            'fullName' => $this->full_name,
            'somaliName' => $payload['somali_name'] ?? null,
            'phone' => $this->phone,
            'alternatePhone' => $this->alternate_phone,
            'email' => $this->email,
            'gender' => $payload['gender'] ?? null,
            'dateOfBirth' => $payload['date_of_birth'] ?? null,
            'maritalStatus' => $payload['marital_status'] ?? null,
            'nationality' => $payload['nationality'] ?? null,
            'country' => $payload['country'] ?? null,
            'occupation' => $payload['occupation'] ?? null,
            'employerOrBusiness' => $payload['employer_or_business'] ?? null,
            'businessSector' => $payload['business_sector'] ?? null,
            'employmentStatus' => $payload['employment_status'] ?? null,
            'address' => $payload['address'] ?? null,
            'neighborhood' => $payload['neighborhood'] ?? null,
            'landmark' => $payload['landmark'] ?? null,
            'district' => $payload['district'] ?? null,
            'region' => $payload['region'] ?? null,
            'identityType' => $payload['identity_type'] ?? null,
            'identityNumberMasked' => $identityNumber === '' ? null : str_repeat('*', max(0, strlen($identityNumber) - 4)).substr($identityNumber, -4),
            'identityIssuer' => $payload['identity_issuer'] ?? null,
            'identityIssuedAt' => $payload['identity_issued_at'] ?? null,
            'identityExpiresAt' => $payload['identity_expires_at'] ?? null,
            'identityAlternativeMethod' => $payload['identity_alternative_method'] ?? null,
            'status' => $this->status,
            'activeGuaranteesCount' => (int) ($this->active_guarantees_count ?? 0),
            'activeExposureByCurrency' => $this->active_exposure_by_currency ?? [],
            'linkedCustomers' => $this->whenLoaded('guarantees', fn () => $this->guarantees
                ->pluck('customer')
                ->filter()
                ->unique('id')
                ->map(fn ($customer) => [
                    'id' => (string) $customer->id,
                    'reference' => $customer->customer_code,
                    'name' => $customer->name,
                ])->values()),
            'documents' => $this->whenLoaded('documents', fn () => $this->documents->map(fn ($document) => [
                'id' => (string) $document->id,
                'documentType' => $document->document_type,
                'name' => $document->original_name,
                'mimeType' => $document->mime_type,
                'sizeBytes' => $document->file_size,
                'status' => $document->status,
                'createdAt' => $document->created_at?->toIso8601String(),
            ])),
            'assessments' => $this->whenLoaded('assessments', fn () => $this->assessments->map(fn ($assessment) => [
                'id' => (string) $assessment->id,
                'currencyCode' => $assessment->currency_code,
                'data' => $assessment->payload,
                'status' => $assessment->status,
                'reviewNotes' => $assessment->review_notes,
                'createdAt' => $assessment->created_at?->toIso8601String(),
            ])),
            'activity' => $this->activity ?? [],
        ];
    }
}
