<?php

use App\Models\JournalEntry;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Services\AccountingProvisioningService;
use App\Services\PostingService;
use App\Support\OrganizationContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$basePath = dirname(__DIR__, 2);
require $basePath.'/vendor/autoload.php';
$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

try {
    $organization = Organization::findOrFail((int) getenv('MFI_ORGANIZATION_ID'));
    app(OrganizationContext::class)->set($organization, new OrganizationMembership([
        'organization_id' => $organization->id,
        'user_id' => 1,
    ]));

    $result = match (getenv('MFI_ACTION')) {
        'provision' => (function () use ($organization): array {
            app(AccountingProvisioningService::class)->provision($organization);

            return ['status' => $organization->fresh()->accounting_status];
        })(),
        'post' => DB::transaction(fn (): array => (function (): array {
            $entry = PostingService::postManual([
                ['account_id' => (int) getenv('MFI_DEBIT_ACCOUNT'), 'debit' => '1', 'credit' => '0'],
                ['account_id' => (int) getenv('MFI_CREDIT_ACCOUNT'), 'debit' => '0', 'credit' => '1'],
            ], [
                'entry_date' => '2026-06-15',
                'source_type' => 'concurrency-test',
                'source_id' => (int) getenv('MFI_WORKER_ID') + 100000,
            ]);

            return ['id' => $entry->id, 'journal_number' => $entry->journal_number];
        })()),
        'post_event' => DB::transaction(fn (): array => (function (): array {
            $entry = PostingService::postEvent(
                PostingService::EVENT_LOAN_REPAYMENT,
                'concurrency-test',
                (int) getenv('MFI_SOURCE_ID'),
                '1.00',
                ['payment_type' => 'cash', 'entry_date' => '2026-06-15']
            );

            return ['id' => $entry->id, 'journal_number' => $entry->journal_number];
        })()),
        'reverse' => DB::transaction(fn (): array => (function (): array {
            $reversal = PostingService::reverse(
                JournalEntry::findOrFail((int) getenv('MFI_ENTRY_ID')),
                null,
                'Concurrent reversal test'
            );

            return ['id' => $reversal->id, 'journal_number' => $reversal->journal_number];
        })()),
        default => throw new RuntimeException('Unsupported concurrency worker action.'),
    };

    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class.': '.$exception->getMessage());
    exit(1);
}
