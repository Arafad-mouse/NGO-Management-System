<?php

namespace App\Services;

use App\Models\CollateralPledge;
use App\Models\FinancingApplication;
use App\Models\FinancingContract;
use App\Models\Guarantee;
use App\Models\Organization;
use InvalidArgumentException;

/**
 * Server-side release gate: the organization's per-product security
 * configuration decides whether guarantor and/or collateral backing is
 * mandatory. Anything short of an accepted application link backed by a fully
 * verified same-organization security record — bound to this contract by a
 * signed agreement or active pledge — fails closed.
 */
class ReleaseSecurityGate
{
    /**
     * @return array{guarantor: array<string, int|string>|null, collateral: array<string, int|string>|null}
     */
    public static function assertSatisfied(FinancingApplication $application, ?FinancingContract $contract = null): array
    {
        $organization = Organization::findOrFail($application->organization_id);
        $config = data_get($organization->settings ?? [], 'financing_products.products.'.$application->product, []);
        $satisfied = ['guarantor' => null, 'collateral' => null];

        if (! empty($config['requires_guarantor'])) {
            $satisfied['guarantor'] = self::guarantorEvidence($application, $contract);
        }

        if (! empty($config['requires_collateral'])) {
            $satisfied['collateral'] = self::collateralEvidence($application, $contract);
        }

        return $satisfied;
    }

    /**
     * @return array<string, int|string>
     */
    private static function guarantorEvidence(FinancingApplication $application, ?FinancingContract $contract): array
    {
        $links = $application->guarantors()
            ->where('financing_application_guarantors.status', 'accepted')
            ->with(['guarantor' => fn ($query) => $query->with('assessments')])
            ->get();

        $failure = 'no accepted guarantor link exists';
        foreach ($links as $link) {
            $guarantor = $link->guarantor;
            if ($guarantor === null || (int) $guarantor->organization_id !== (int) $application->organization_id) {
                $failure = 'the accepted guarantor is not visible in this organization';

                continue;
            }
            if ($guarantor->status !== 'verified') {
                $failure = "guarantor {$guarantor->reference} is {$guarantor->status}, not verified";

                continue;
            }
            if (! $guarantor->assessments->where('status', 'verified')->where('currency_code', $application->currency_code)->count()) {
                $failure = "guarantor {$guarantor->reference} has no verified eligibility assessment in {$application->currency_code}";

                continue;
            }

            // A signed agreement must bind the guarantor to this specific contract.
            if ($contract !== null) {
                $agreement = Guarantee::where('organization_id', $application->organization_id)
                    ->where('guarantor_id', $guarantor->id)
                    ->where('customer_id', $application->customer_id)
                    ->where('contract_type', 'financing_contract')
                    ->where('contract_id', $contract->reference)
                    ->whereIn('status', ['approved', 'active'])
                    ->where(fn ($query) => $query->whereNull('expiry_date')->orWhere('expiry_date', '>=', now()->format('Y-m-d')))
                    ->first();
                if ($agreement === null) {
                    $failure = "guarantor {$guarantor->reference} has no approved, unexpired signed guarantee agreement for contract {$contract->reference}";

                    continue;
                }

                return [
                    'link_id' => $link->id,
                    'guarantor_id' => $guarantor->id,
                    'guarantee_id' => $agreement->id,
                    'guarantee_reference' => $agreement->reference,
                ];
            }

            return ['link_id' => $link->id, 'guarantor_id' => $guarantor->id];
        }

        throw new InvalidArgumentException(
            "Application {$application->reference}: this product requires a guarantor, but {$failure}. Release authorization is blocked."
        );
    }

    /**
     * @return array<string, int|string>
     */
    private static function collateralEvidence(FinancingApplication $application, ?FinancingContract $contract): array
    {
        $links = $application->collaterals()
            ->where('financing_application_collaterals.status', 'accepted')
            ->with('collateral')
            ->get();

        $failure = 'no accepted collateral link exists';
        foreach ($links as $link) {
            $asset = $link->collateral;
            if ($asset === null || (int) $asset->organization_id !== (int) $application->organization_id) {
                $failure = 'the accepted collateral asset is not visible in this organization';

                continue;
            }
            if (! in_array($asset->status, ['available', 'pledged'], true)) {
                $failure = "asset {$asset->reference} is {$asset->status}";

                continue;
            }
            if (! $asset->valuations()->where('status', 'verified')->exists()) {
                $failure = "asset {$asset->reference} has no verified valuation";

                continue;
            }
            if ($asset->lien_status === 'disclosed') {
                $failure = "asset {$asset->reference} carries an unresolved disclosed lien";

                continue;
            }

            // The asset must be actively pledged to this specific contract —
            // an available-but-unpledged asset secures nothing.
            if ($contract !== null) {
                $pledge = CollateralPledge::where('organization_id', $application->organization_id)
                    ->where('collateral_asset_id', $asset->id)
                    ->where('contract_type', 'financing_contract')
                    ->where('contract_id', $contract->reference)
                    ->where('status', 'pledged')
                    ->first();
                if ($pledge === null) {
                    $failure = "asset {$asset->reference} is not actively pledged to contract {$contract->reference}";

                    continue;
                }

                return [
                    'link_id' => $link->id,
                    'collateral_asset_id' => $asset->id,
                    'pledge_id' => $pledge->id,
                ];
            }

            if ($asset->status !== 'available') {
                $failure = "asset {$asset->reference} is {$asset->status}, not available";

                continue;
            }

            return ['link_id' => $link->id, 'collateral_asset_id' => $asset->id];
        }

        throw new InvalidArgumentException(
            "Application {$application->reference}: this product requires collateral, but {$failure}. Release authorization is blocked."
        );
    }
}
