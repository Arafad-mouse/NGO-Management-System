<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CollateralResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'reference' => $this->reference,
            'branchId' => (string) $this->branch_id,
            'customerId' => (string) $this->customer_id,
            'category' => $this->category,
            'name' => $this->name,
            'ownerName' => $this->owner_name,
            'estimatedValue' => $this->estimated_value === null ? null : (string) $this->estimated_value,
            'assessedValue' => $this->assessed_value === null ? null : (string) $this->assessed_value,
            'currencyCode' => $this->currency_code,
            'attributes' => $this->attributes ?? [],
            'status' => $this->status,
            'submittedAt' => $this->submitted_at?->toIso8601String(),
            'reviewNotes' => $this->review_notes,
            'activePledgesCount' => $this->active_pledges_count ?? null,
            'customer' => $this->whenLoaded('customer', fn () => [
                'id' => (string) $this->customer->id,
                'reference' => $this->customer->customer_code,
                'name' => $this->customer->name,
                'phone' => $this->customer->phone,
            ]),
            'documents' => $this->whenLoaded('documents', fn () => $this->documents->map(fn ($document) => [
                'id' => (string) $document->id,
                'documentType' => $document->document_type,
                'name' => $document->original_name,
                'mimeType' => $document->mime_type,
                'sizeBytes' => $document->file_size,
                'createdAt' => $document->created_at?->toIso8601String(),
            ])),
            'valuations' => $this->whenLoaded('valuations', fn () => $this->valuations->map(fn ($valuation) => [
                'id' => (string) $valuation->id,
                'version' => $valuation->version,
                'currencyCode' => $valuation->currency_code,
                'estimatedValue' => $valuation->estimated_value === null ? null : (string) $valuation->estimated_value,
                'marketValue' => $valuation->market_value === null ? null : (string) $valuation->market_value,
                'assessedValue' => $valuation->assessed_value === null ? null : (string) $valuation->assessed_value,
                'valuationDate' => $valuation->valuation_date?->format('Y-m-d'),
                'valuatorName' => $valuation->valuator_name,
                'valuatorReference' => $valuation->valuator_reference,
                'notes' => $valuation->notes,
                'status' => $valuation->status,
                'reviewNotes' => $valuation->review_notes,
                'createdAt' => $valuation->created_at?->toIso8601String(),
            ])),
            'pledges' => $this->whenLoaded('pledges', fn () => $this->pledges->map(fn ($pledge) => [
                'id' => (string) $pledge->id,
                'loanId' => $pledge->loan_id === null ? null : (string) $pledge->loan_id,
                'contractReference' => $pledge->loan?->loan_number ?? $pledge->contract_id,
                'contractType' => $pledge->contract_type,
                'financingAmount' => (string) $pledge->financing_amount,
                'collateralValue' => (string) $pledge->collateral_value,
                'ltvPercent' => $pledge->ltv_percent === null ? null : (string) $pledge->ltv_percent,
                'currencyCode' => $pledge->currency_code,
                'pledgedAt' => $pledge->pledged_at?->format('Y-m-d'),
                'status' => $pledge->status,
                'releasedAt' => $pledge->released_at?->toIso8601String(),
                'releaseReason' => $pledge->release_reason,
            ])),
            'activity' => $this->activity ?? [],
        ];
    }
}
