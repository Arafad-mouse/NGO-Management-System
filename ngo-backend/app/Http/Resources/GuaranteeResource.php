<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GuaranteeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'reference' => $this->reference,
            'guarantorId' => (string) $this->guarantor_id,
            'customerId' => (string) $this->customer_id,
            'contractReference' => $this->loan?->loan_number ?? $this->contract_id,
            'contractType' => $this->contract_type,
            'relationship' => $this->relationship,
            'proposedAmount' => (string) $this->proposed_amount,
            'approvedAmount' => $this->approved_amount === null ? null : (string) $this->approved_amount,
            'currencyCode' => $this->currency_code,
            'startDate' => $this->start_date?->format('Y-m-d'),
            'expiryDate' => $this->expiry_date?->format('Y-m-d'),
            'conditions' => $this->conditions,
            'status' => $this->status,
            'guarantor' => $this->whenLoaded('guarantor', fn () => [
                'id' => (string) $this->guarantor->id,
                'reference' => $this->guarantor->reference,
                'fullName' => $this->guarantor->full_name,
                'phone' => $this->guarantor->phone,
                'status' => $this->guarantor->status,
            ]),
            'customer' => $this->whenLoaded('customer', fn () => [
                'id' => (string) $this->customer->id,
                'reference' => $this->customer->customer_code,
                'name' => $this->customer->name,
                'phone' => $this->customer->phone,
            ]),
            'contract' => $this->whenLoaded('loan', fn () => [
                'status' => $this->loan?->status,
                'originalAmount' => (string) ($this->loan?->total_payable_amount ?? '0.00'),
                'outstanding' => (string) ($this->loan?->cached_outstanding ?? '0.00'),
                'startDate' => $this->loan?->start_date?->format('Y-m-d'),
                'endDate' => $this->loan?->end_date?->format('Y-m-d'),
            ]),
            'consents' => $this->whenLoaded('consent', fn () => $this->consent ? [[
                'termsVersion' => $this->consent->terms_version,
                'method' => $this->consent->method,
                'consentedName' => $this->consent->consented_name,
                'consentedAt' => $this->consent->consented_at?->toIso8601String(),
            ]] : []),
            'approvals' => $this->whenLoaded('approvals', fn () => $this->approvals->map(fn ($approval) => [
                'decision' => $approval->decision,
                'approvedAmount' => $approval->approved_amount === null ? null : (string) $approval->approved_amount,
                'notes' => $approval->notes,
                'reviewedAt' => $approval->decided_at?->toIso8601String(),
            ])),
            'releases' => $this->whenLoaded('release', fn () => $this->release ? [[
                'reason' => $this->release->reason,
                'releasedAt' => $this->release->released_at?->toIso8601String(),
            ]] : []),
        ];
    }
}
