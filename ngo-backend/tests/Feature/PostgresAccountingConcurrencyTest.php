<?php

namespace Tests\Feature;

use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Services\AccountingProvisioningService;
use App\Services\PostingService;
use App\Support\OrganizationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class PostgresAccountingConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected array $connectionsToTransact = [];

    public function test_concurrent_provisioning_is_idempotent_across_processes(): void
    {
        $this->requirePostgres();
        $organization = Organization::factory()->create(['primary_currency' => 'USD']);

        $results = $this->runWorkers('provision', $organization->id, 4);

        $this->assertSame(4, count($results));
        $this->assertSame('ready', $organization->fresh()->accounting_status);
        $legacyOrganizationId = Organization::where('is_legacy', true)->value('id');
        $this->assertSame(
            GlAccount::withoutGlobalScopes()->where('organization_id', $legacyOrganizationId)->count(),
            GlAccount::withoutGlobalScopes()->where('organization_id', $organization->id)->count()
        );
        $this->assertSame(
            DB::table('account_mappings')->where('organization_id', $legacyOrganizationId)->count(),
            DB::table('account_mappings')->where('organization_id', $organization->id)->count()
        );
        $this->assertSame(
            DB::table('journals')->where('organization_id', $legacyOrganizationId)->count(),
            DB::table('journals')->where('organization_id', $organization->id)->count()
        );
    }

    public function test_concurrent_postings_allocate_distinct_journal_numbers(): void
    {
        $this->requirePostgres();
        $organization = Organization::factory()->create(['primary_currency' => 'USD']);
        app(AccountingProvisioningService::class)->provision($organization);
        $accountIds = GlAccount::withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->whereIn('code', ['1010', '1100'])
            ->orderBy('code')
            ->pluck('id')
            ->all();

        $results = $this->runWorkers('post', $organization->id, 6, [
            'MFI_DEBIT_ACCOUNT' => (string) $accountIds[0],
            'MFI_CREDIT_ACCOUNT' => (string) $accountIds[1],
        ]);
        $numbers = array_column($results, 'journal_number');
        sort($numbers);

        $this->assertSame(array_map(
            static fn (int $number): string => sprintf('JV-2026-%06d', $number),
            range(1, 6)
        ), $numbers);
        $this->assertSame(6, DB::table('journal_entries')
            ->where('organization_id', $organization->id)
            ->where('event', 'manual')
            ->count());
        $this->assertPostedJournalsAreBalanced($organization->id);
    }

    public function test_simultaneous_duplicate_events_return_the_same_journal(): void
    {
        $this->requirePostgres();
        $organization = Organization::factory()->create(['primary_currency' => 'USD']);
        app(AccountingProvisioningService::class)->provision($organization);

        $results = $this->runWorkers('post_event', $organization->id, 4, [
            'MFI_SOURCE_ID' => (string) random_int(1000000, 9999999),
        ]);

        $this->assertCount(1, array_unique(array_column($results, 'id')));
        $this->assertSame(1, DB::table('journal_entries')
            ->where('organization_id', $organization->id)
            ->where('source_type', 'concurrency-test')
            ->where('event', PostingService::EVENT_LOAN_REPAYMENT)
            ->count());
        $this->assertPostedJournalsAreBalanced($organization->id);
    }

    public function test_simultaneous_reversals_create_one_compensating_journal(): void
    {
        $this->requirePostgres();
        $organization = Organization::factory()->create(['primary_currency' => 'USD']);
        app(AccountingProvisioningService::class)->provision($organization);
        $this->setOrganizationContext($organization);
        $accounts = GlAccount::withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->whereIn('code', ['1010', '1100'])
            ->orderBy('code')
            ->pluck('id')
            ->all();
        $original = DB::transaction(fn (): JournalEntry => PostingService::postManual([
            ['account_id' => $accounts[0], 'debit' => '1', 'credit' => '0'],
            ['account_id' => $accounts[1], 'debit' => '0', 'credit' => '1'],
        ], ['entry_date' => '2026-06-15']));

        $results = $this->runWorkers('reverse', $organization->id, 3, [
            'MFI_ENTRY_ID' => (string) $original->id,
        ]);

        $this->assertCount(1, array_unique(array_column($results, 'id')));
        $this->assertSame(1, DB::table('journal_entries')
            ->where('organization_id', $organization->id)
            ->where('reverses_id', $original->id)
            ->count());
        $this->assertSame('reversed', $original->fresh()->status);
        $this->assertPostedJournalsAreBalanced($organization->id);
    }

    public function test_rollback_after_posting_leaves_no_partial_journal_or_sequence(): void
    {
        $this->requirePostgres();
        $organization = Organization::factory()->create(['primary_currency' => 'USD']);
        app(AccountingProvisioningService::class)->provision($organization);
        $this->setOrganizationContext($organization);
        $accounts = GlAccount::withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->whereIn('code', ['1010', '1100'])
            ->orderBy('code')
            ->pluck('id')
            ->all();
        $journalId = (int) DB::table('journals')
            ->where('organization_id', $organization->id)
            ->where('code', 'JV')
            ->value('id');
        $sequenceKey = "journal_number:{$organization->id}:{$journalId}:2026";
        $journalCount = DB::table('journal_entries')->where('organization_id', $organization->id)->count();
        $lineCount = DB::table('journal_lines')->where('organization_id', $organization->id)->count();

        try {
            DB::transaction(function () use ($accounts): void {
                PostingService::postManual([
                    ['account_id' => $accounts[0], 'debit' => '1', 'credit' => '0'],
                    ['account_id' => $accounts[1], 'debit' => '0', 'credit' => '1'],
                ], ['entry_date' => '2026-06-15']);
                throw new RuntimeException('Simulated downstream failure.');
            });
            $this->fail('Expected the simulated posting transaction failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated downstream failure.', $exception->getMessage());
        }

        $this->assertSame($journalCount, DB::table('journal_entries')->where('organization_id', $organization->id)->count());
        $this->assertSame($lineCount, DB::table('journal_lines')->where('organization_id', $organization->id)->count());
        $this->assertDatabaseMissing('sequences', ['key' => $sequenceKey]);
    }

    private function requirePostgres(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Concurrent accounting tests require the isolated PostgreSQL test database.');
        }
    }

    private function setOrganizationContext(Organization $organization): void
    {
        app(OrganizationContext::class)->set($organization, new OrganizationMembership([
            'organization_id' => $organization->id,
            'user_id' => 1,
        ]));
    }

    private function assertPostedJournalsAreBalanced(int $organizationId): void
    {
        $entries = DB::table('journal_entries')
            ->where('organization_id', $organizationId)
            ->where('status', 'posted')
            ->get(['id']);

        foreach ($entries as $entry) {
            $totals = DB::table('journal_lines')
                ->where('journal_entry_id', $entry->id)
                ->selectRaw('SUM(debit) AS debit_total, SUM(credit) AS credit_total')
                ->first();

            $this->assertSame((string) $totals->debit_total, (string) $totals->credit_total);
        }
    }

    /**
     * @param  array<string, string>  $extraEnvironment
     * @return array<int, array<string, mixed>>
     */
    private function runWorkers(string $action, int $organizationId, int $count, array $extraEnvironment = []): array
    {
        $connection = config('database.connections.pgsql');
        $results = [];
        $processes = [];
        $workerPath = base_path('tests/Support/postgres_accounting_worker.php');

        for ($index = 0; $index < $count; $index++) {
            $environment = [
                'APP_ENV' => 'testing',
                'APP_KEY' => (string) config('app.key'),
                'DB_CONNECTION' => 'pgsql',
                'DB_HOST' => (string) $connection['host'],
                'DB_PORT' => (string) $connection['port'],
                'DB_DATABASE' => (string) $connection['database'],
                'DB_USERNAME' => (string) $connection['username'],
                'DB_PASSWORD' => (string) ($connection['password'] ?? ''),
                'MFI_ACTION' => $action,
                'MFI_ORGANIZATION_ID' => (string) $organizationId,
                'MFI_WORKER_ID' => (string) $index,
            ] + $extraEnvironment;
            $pipes = [];
            $process = proc_open([PHP_BINARY, $workerPath], [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes, base_path(), $environment);

            if (! is_resource($process)) {
                throw new RuntimeException('Could not start a PostgreSQL accounting worker.');
            }
            fclose($pipes[0]);
            $processes[] = [$process, $pipes[1], $pipes[2]];
        }

        foreach ($processes as [$process, $stdout, $stderr]) {
            $output = stream_get_contents($stdout);
            $error = stream_get_contents($stderr);
            fclose($stdout);
            fclose($stderr);
            $exitCode = proc_close($process);

            if ($exitCode !== 0) {
                throw new RuntimeException("PostgreSQL accounting worker failed: {$error}");
            }
            $results[] = json_decode(trim($output), true, flags: JSON_THROW_ON_ERROR);
        }

        return $results;
    }
}
