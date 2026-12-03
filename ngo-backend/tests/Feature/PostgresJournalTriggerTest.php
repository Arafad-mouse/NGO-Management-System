<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\PostingService;
use App\Support\OrganizationContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Proves the plpgsql transition matrix itself: even if the service layer is
 * bypassed (a bug, a script, a future write path), the database rejects every
 * mutation outside the draft -> submitted -> posted lifecycle.
 */
class PostgresJournalTriggerTest extends TestCase
{
    use RefreshDatabase;

    protected User $maker;

    protected User $checker;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Trigger enforcement tests require PostgreSQL.');
        }

        $branch = Branch::create([
            'code' => 'BR-TG', 'name' => 'Trigger Branch', 'address' => 'A', 'phone' => '1', 'status' => 'active',
        ]);
        $this->maker = User::create([
            'name' => 'Maker', 'phone' => '01711000021', 'password' => bcrypt('x'),
            'branch_id' => $branch->id, 'role' => 'manager', 'status' => 'active',
        ]);
        $this->checker = User::create([
            'name' => 'Checker', 'phone' => '01711000022', 'password' => bcrypt('x'),
            'branch_id' => $branch->id, 'role' => 'admin', 'status' => 'active',
        ]);
        $organization = Organization::where('is_legacy', true)->firstOrFail();
        app(OrganizationContext::class)->set($organization, OrganizationMembership::create([
            'organization_id' => $organization->id,
            'user_id' => $this->maker->id,
            'branch_id' => $branch->id,
            'application_role' => 'manager',
            'status' => 'active',
        ]));
    }

    private function draft(): JournalEntry
    {
        return PostingService::createDraft([
            ['account_id' => GlAccount::byCode('1010')->id, 'debit' => '100', 'credit' => '0'],
            ['account_id' => GlAccount::byCode('4010')->id, 'debit' => '0', 'credit' => '100'],
        ], ['actor' => $this->maker]);
    }

    private function posted(): JournalEntry
    {
        $je = $this->draft();
        PostingService::submitDraft($je, $this->maker);

        return PostingService::approveAndPost($je, $this->checker);
    }

    public function test_direct_insert_as_posted_is_rejected(): void
    {
        $je = $this->draft();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('JOURNAL_TRANSITION_INVALID');
        DB::statement('INSERT INTO journal_entries (organization_id, journal_id, event, entry_date, currency, fx_rate, status)
            VALUES (?, ?, \'manual\', \'2026-12-02\', \'SLSH\', 1, \'posted\')', [$je->organization_id, $je->journal_id]);
    }

    public function test_submit_cannot_mutate_content(): void
    {
        $je = $this->draft();

        $this->expectException(QueryException::class);
        DB::statement("UPDATE journal_entries SET status = 'submitted', memo = 'smuggled' WHERE id = ?", [$je->id]);
    }

    public function test_submitted_content_is_frozen(): void
    {
        $je = $this->draft();
        PostingService::submitDraft($je, $this->maker);

        $this->expectException(QueryException::class);
        DB::statement("UPDATE journal_entries SET memo = 'edit after submit' WHERE id = ?", [$je->id]);
    }

    public function test_posted_entry_is_immutable(): void
    {
        $je = $this->posted();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('immutable');
        DB::statement('UPDATE journal_entries SET memo = ? WHERE id = ?', ['tamper', $je->id]);
    }

    public function test_posted_entry_lines_are_immutable(): void
    {
        $je = $this->posted();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('immutable');
        DB::statement('UPDATE journal_lines SET debit = 999 WHERE journal_entry_id = ?', [$je->id]);
    }

    public function test_posted_entry_cannot_be_deleted(): void
    {
        $je = $this->posted();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('immutable');
        DB::statement('DELETE FROM journal_entries WHERE id = ?', [$je->id]);
    }

    public function test_draft_can_be_edited_and_deleted(): void
    {
        $je = $this->draft();

        DB::statement("UPDATE journal_entries SET memo = 'draft edit' WHERE id = ?", [$je->id]);
        $this->assertEquals('draft edit', $je->fresh()->memo);

        DB::statement('DELETE FROM journal_entries WHERE id = ?', [$je->id]);
        $this->assertNull(JournalEntry::withoutGlobalScopes()->find($je->id));
    }

    public function test_legitimate_lifecycle_transitions_pass_the_triggers(): void
    {
        $je = $this->posted();
        $this->assertEquals('posted', $je->status);

        // Reversal path still works: posted -> reversed with core fields frozen.
        $reversal = PostingService::reverse($je, $this->checker, 'correction');
        $this->assertEquals('posted', $reversal->status);
        $this->assertEquals('reversed', $je->fresh()->status);
    }

    public function test_lines_cannot_be_added_after_submission(): void
    {
        $je = $this->draft();
        PostingService::submitDraft($je, $this->maker);

        $this->expectException(QueryException::class);
        DB::statement('INSERT INTO journal_lines (organization_id, journal_entry_id, account_id, debit, credit, base_debit, base_credit)
            VALUES (?, ?, ?, 10, 0, 10, 0)', [$je->organization_id, $je->id, GlAccount::byCode('1010')->id]);
    }
}
