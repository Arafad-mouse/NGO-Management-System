<?php

namespace App\Services;

use App\Models\Guarantee;
use App\Models\Guarantor;
use App\Models\Organization;
use App\Support\OrganizationContext;

class GuarantorExposureService
{
    /**
     * @return array<string, string>
     */
    public function limits(): array
    {
        $organizationId = app(OrganizationContext::class)->id();
        $settings = Organization::find($organizationId)?->settings ?? [];
        $limits = $settings['guarantee_exposure_limits'] ?? [];

        return is_array($limits) ? $limits : [];
    }

    public function policyConfigured(): bool
    {
        return $this->limits() !== [];
    }

    public function assertCanReserve(Guarantor $guarantor, string $amount, string $currencyCode, ?int $exceptGuaranteeId = null, bool $requirePolicy = true): void
    {
        $limit = $this->limits()[$currencyCode] ?? null;
        if (! is_numeric($limit) && ! $requirePolicy) {
            return;
        }
        abort_unless(is_numeric($limit) && bccomp((string) $limit, '0', 2) === 1, 422, 'Guarantee exposure policy is not configured for this currency.');

        $reserved = '0.00';
        $commitments = Guarantee::query()
            ->where('guarantor_id', $guarantor->id)
            ->where('currency_code', $currencyCode)
            ->whereIn('status', ['pending_approval', 'approved', 'active'])
            ->when($exceptGuaranteeId, fn ($query) => $query->whereKeyNot($exceptGuaranteeId))
            ->get(['status', 'proposed_amount', 'approved_amount']);

        foreach ($commitments as $commitment) {
            $reserved = bcadd(
                $reserved,
                in_array($commitment->status, ['approved', 'active'], true)
                    ? (string) $commitment->approved_amount
                    : (string) $commitment->proposed_amount,
                2
            );
        }

        abort_if(bccomp(bcadd($reserved, $amount, 2), (string) $limit, 2) === 1, 422, 'The proposed commitment exceeds the configured guarantor exposure limit.');
    }
}
