<?php

namespace App\Services;

use App\Models\Organization;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class AccountingProvisioningService
{
    public function provision(Organization $organization): void
    {
        try {
            DB::transaction(function () use ($organization): void {
                $tenant = Organization::query()
                    ->lockForUpdate()
                    ->findOrFail($organization->id);

                if ($tenant->accounting_status === 'ready' && $this->isComplete($tenant->id)) {
                    return;
                }

                $tenant->accounting_status = 'provisioning';
                $tenant->save();

                $templateOrganizationId = Organization::query()
                    ->where('is_legacy', true)
                    ->value('id');

                if (! $templateOrganizationId) {
                    throw new RuntimeException('The default accounting template is unavailable.');
                }

                $functionalCurrency = strtoupper($tenant->primary_currency ?: 'SLSH');
                if (! DB::table('currencies')->where('code', $functionalCurrency)->exists()) {
                    throw new RuntimeException("Unsupported functional currency '{$functionalCurrency}'.");
                }

                $tenant->primary_currency = $functionalCurrency;
                $tenant->save();

                $journals = $this->ensureJournals($tenant->id);
                $accounts = $this->copyAccounts((int) $templateOrganizationId, $tenant->id);
                $this->copyPeriods((int) $templateOrganizationId, $tenant->id);
                $this->ensureCurrentPeriod($tenant->id);
                $this->copyMappings((int) $templateOrganizationId, $tenant->id, $accounts, $journals);
                $this->attachExistingEntries($tenant->id, $journals['JV']);

                if (! $this->isComplete($tenant->id)) {
                    throw new RuntimeException('The accounting environment is incomplete.');
                }

                $tenant->accounting_status = 'ready';
                $tenant->save();
            });
        } catch (Throwable $exception) {
            Organization::query()
                ->whereKey($organization->id)
                ->update(['accounting_status' => 'failed']);

            throw $exception;
        }
    }

    private function isComplete(int $organizationId): bool
    {
        $today = now()->toDateString();

        return DB::table('chart_of_accounts')->where('organization_id', $organizationId)->exists()
            && DB::table('account_mappings')->where('organization_id', $organizationId)
                ->whereNotNull('journal_id')->exists()
            && ! DB::table('account_mappings')->where('organization_id', $organizationId)
                ->whereNull('journal_id')->exists()
            && DB::table('journals')->where('organization_id', $organizationId)
                ->where('code', 'JV')->where('is_active', true)->exists()
            && DB::table('accounting_periods')->where('organization_id', $organizationId)
                ->where('status', 'open')->whereDate('start_date', '<=', $today)
                ->whereDate('end_date', '>=', $today)->exists()
            && DB::table('currencies')
                ->where('code', Organization::query()->whereKey($organizationId)->value('primary_currency'))
                ->exists();
    }

    /**
     * @return array<string, int>
     */
    private function ensureJournals(int $organizationId): array
    {
        $defaults = [
            'JV' => ['General Journal', 'general'],
            'CASH' => ['Cash Journal', 'cash'],
            'BANK' => ['Bank Journal', 'bank'],
            'MOB' => ['Mobile Money Journal', 'mobile'],
        ];
        $journals = [];

        foreach ($defaults as $code => [$name, $type]) {
            DB::table('journals')->insertOrIgnore([
                'organization_id' => $organizationId,
                'code' => $code,
                'name' => $name,
                'type' => $type,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $journals[$code] = (int) DB::table('journals')
                ->where('organization_id', $organizationId)
                ->where('code', $code)
                ->value('id');
        }

        return $journals;
    }

    /**
     * @return array<string, int>
     */
    private function copyAccounts(int $templateOrganizationId, int $organizationId): array
    {
        $templateAccounts = DB::table('chart_of_accounts')
            ->where('organization_id', $templateOrganizationId)
            ->orderBy('id')
            ->get();
        $accountIdsByCode = [];

        foreach ($templateAccounts as $templateAccount) {
            $parentCode = $templateAccount->parent_id
                ? DB::table('chart_of_accounts')->where('id', $templateAccount->parent_id)->value('code')
                : null;
            $parentId = $parentCode ? ($accountIdsByCode[$parentCode] ?? null) : null;

            if ($parentCode && ! $parentId) {
                throw new RuntimeException("Accounting template parent '{$parentCode}' is invalid.");
            }

            DB::table('chart_of_accounts')->insertOrIgnore([
                'organization_id' => $organizationId,
                'code' => $templateAccount->code,
                'name' => $templateAccount->name,
                'type' => $templateAccount->type,
                'currency' => $templateAccount->currency,
                'parent_id' => $parentId,
                'is_postable' => $templateAccount->is_postable,
                'is_active' => $templateAccount->is_active,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $accountIdsByCode[$templateAccount->code] = (int) DB::table('chart_of_accounts')
                ->where('organization_id', $organizationId)
                ->where('code', $templateAccount->code)
                ->value('id');
        }

        if ($templateAccounts->isNotEmpty() && $accountIdsByCode === []) {
            throw new RuntimeException('The default chart of accounts could not be provisioned.');
        }

        return $accountIdsByCode;
    }

    private function copyPeriods(int $templateOrganizationId, int $organizationId): void
    {
        foreach (DB::table('accounting_periods')
            ->where('organization_id', $templateOrganizationId)
            ->orderBy('start_date')
            ->get() as $period) {
            DB::table('accounting_periods')->insertOrIgnore([
                'organization_id' => $organizationId,
                'name' => $period->name,
                'start_date' => $period->start_date,
                'end_date' => $period->end_date,
                'status' => $period->status,
                'closed_at' => $period->closed_at,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function ensureCurrentPeriod(int $organizationId): void
    {
        $today = now();
        $covered = DB::table('accounting_periods')
            ->where('organization_id', $organizationId)
            ->where('status', 'open')
            ->whereDate('start_date', '<=', $today)
            ->whereDate('end_date', '>=', $today)
            ->exists();

        if ($covered) {
            return;
        }

        $year = $today->year;
        $name = "FY-{$year}";
        if (DB::table('accounting_periods')->where('organization_id', $organizationId)->where('name', $name)->exists()) {
            throw new RuntimeException("Accounting period '{$name}' exists but is not open.");
        }

        DB::table('accounting_periods')->insert([
            'organization_id' => $organizationId,
            'name' => $name,
            'start_date' => "{$year}-01-01",
            'end_date' => "{$year}-12-31",
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, int>  $accountIdsByCode
     * @param  array<string, int>  $journalIdsByCode
     */
    private function copyMappings(
        int $templateOrganizationId,
        int $organizationId,
        array $accountIdsByCode,
        array $journalIdsByCode
    ): void {
        foreach (DB::table('account_mappings')
            ->where('organization_id', $templateOrganizationId)
            ->orderBy('id')
            ->get() as $mapping) {
            $debitCode = DB::table('chart_of_accounts')->where('id', $mapping->debit_account_id)->value('code');
            $creditCode = DB::table('chart_of_accounts')->where('id', $mapping->credit_account_id)->value('code');
            $journalCode = match ($mapping->payment_type) {
                'cash', '' => 'CASH',
                'bank' => 'BANK',
                'mobile_banking' => 'MOB',
                default => 'JV',
            };

            if (! isset($accountIdsByCode[$debitCode], $accountIdsByCode[$creditCode])) {
                throw new RuntimeException("Accounting mapping '{$mapping->event}' references a missing account.");
            }

            DB::table('account_mappings')->insertOrIgnore([
                'organization_id' => $organizationId,
                'event' => $mapping->event,
                'payment_type' => $mapping->payment_type,
                'debit_account_id' => $accountIdsByCode[$debitCode],
                'credit_account_id' => $accountIdsByCode[$creditCode],
                'journal_id' => $journalIdsByCode[$journalCode],
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('account_mappings')
                ->where('organization_id', $organizationId)
                ->where('event', $mapping->event)
                ->where('payment_type', $mapping->payment_type)
                ->whereNull('journal_id')
                ->update(['journal_id' => $journalIdsByCode[$journalCode]]);
        }
    }

    private function attachExistingEntries(int $organizationId, int $generalJournalId): void
    {
        DB::table('journal_entries')
            ->where('organization_id', $organizationId)
            ->whereNull('journal_id')
            ->update(['journal_id' => $generalJournalId]);

        $maxBySequence = [];
        foreach (DB::table('journal_entries')
            ->where('organization_id', $organizationId)
            ->where('journal_id', $generalJournalId)
            ->get(['journal_number', 'entry_date']) as $entry) {
            if (preg_match('/^[A-Z]+-(\d{4})-(\d+)$/', $entry->journal_number, $matches) !== 1) {
                continue;
            }

            $year = $matches[1];
            $counter = (int) $matches[2];
            $key = "journal_number:{$organizationId}:{$generalJournalId}:{$year}";
            $maxBySequence[$key] = max($maxBySequence[$key] ?? 0, $counter);
        }

        foreach ($maxBySequence as $key => $value) {
            DB::table('sequences')->insertOrIgnore(['key' => $key, 'value' => $value]);
        }
    }
}
