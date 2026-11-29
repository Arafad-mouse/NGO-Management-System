<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FinancingApplicationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'reference' => $this->reference,
            'branchId' => (string) $this->branch_id,
            'customerId' => (string) $this->customer_id,
            'product' => $this->product,
            'customerType' => $this->customer_type,
            'requestedAmount' => (string) $this->requested_amount,
            'currencyCode' => $this->currency_code,
            'productPayload' => $this->product_payload ?? [],
            'assessment' => $this->assessment ?? [],
            'status' => $this->status,
            'decisionReason' => $this->decision_reason,
            'submittedAt' => $this->submitted_at?->toIso8601String(),
            'reviewedAt' => $this->reviewed_at?->toIso8601String(),
            'decidedAt' => $this->decided_at?->toIso8601String(),
            'assignedOfficerId' => $this->assigned_officer_id === null ? null : (string) $this->assigned_officer_id,
            'createdBy' => $this->created_by === null ? null : (string) $this->created_by,
            'documentsCount' => $this->documents_count ?? null,
            'guarantorsCount' => $this->guarantors_count ?? null,
            'collateralsCount' => $this->collaterals_count ?? null,
            'customer' => $this->whenLoaded('customer', fn () => [
                'id' => (string) $this->customer->id,
                'reference' => $this->customer->customer_code,
                'name' => $this->customer->name,
                'phone' => $this->customer->phone,
                'customerType' => $this->customer->customer_type,
                'kycStatus' => $this->customer->kyc_status,
                'nid' => $this->customer->nid,
                'address' => $this->customer->address,
            ]),
            'branch' => $this->whenLoaded('branch', fn () => [
                'id' => (string) $this->branch->id,
                'name' => $this->branch->name,
            ]),
            'assignedOfficer' => $this->whenLoaded('assignedOfficer', fn () => $this->assignedOfficer ? [
                'id' => (string) $this->assignedOfficer->id,
                'name' => $this->assignedOfficer->name,
            ] : null),
            'creator' => $this->whenLoaded('creator', fn () => $this->creator ? [
                'id' => (string) $this->creator->id,
                'name' => $this->creator->name,
            ] : null),
            'submitter' => $this->whenLoaded('submitter', fn () => $this->submitter ? [
                'id' => (string) $this->submitter->id,
                'name' => $this->submitter->name,
            ] : null),
            'documents' => $this->whenLoaded('documents', fn () => $this->documents->map(fn ($document) => [
                'id' => (string) $document->id,
                'documentType' => $document->document_type,
                'name' => $document->original_name,
                'mimeType' => $document->mime_type,
                'sizeBytes' => $document->file_size,
                'uploadedBy' => $document->uploader?->name,
                'createdAt' => $document->created_at?->toIso8601String(),
            ])),
            'guarantors' => $this->whenLoaded('guarantors', fn () => $this->guarantors->map(fn ($link) => [
                'id' => (string) $link->id,
                'guarantorId' => (string) $link->guarantor_id,
                'status' => $link->status,
                'reviewNotes' => $link->review_notes,
                'reviewedAt' => $link->reviewed_at?->toIso8601String(),
                'guarantor' => $link->guarantor ? [
                    'id' => (string) $link->guarantor->id,
                    'reference' => $link->guarantor->reference,
                    'name' => $link->guarantor->full_name,
                    'phone' => $link->guarantor->phone,
                    'status' => $link->guarantor->status,
                ] : null,
            ])),
            'collaterals' => $this->whenLoaded('collaterals', fn () => $this->collaterals->map(fn ($link) => [
                'id' => (string) $link->id,
                'collateralAssetId' => (string) $link->collateral_asset_id,
                'status' => $link->status,
                'reviewNotes' => $link->review_notes,
                'reviewedAt' => $link->reviewed_at?->toIso8601String(),
                'collateral' => $link->collateral ? [
                    'id' => (string) $link->collateral->id,
                    'reference' => $link->collateral->reference,
                    'name' => $link->collateral->name,
                    'category' => $link->collateral->category,
                    'status' => $link->collateral->status,
                    'assessedValue' => $link->collateral->assessed_value === null ? null : (string) $link->collateral->assessed_value,
                    'currencyCode' => $link->collateral->currency_code,
                ] : null,
            ])),
            'activity' => $this->activity ?? [],
        ];
    }
}
