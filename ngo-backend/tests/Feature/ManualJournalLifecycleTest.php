<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\GlAccount;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\PostingService;
use App\Support\OrganizationContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class ManualJournalLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected User $maker;

    protected User $checker;

    protected User $managerChecker;

    protected Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::create([
            'code' => 'BR-LC', 'name' => 'Lifecycle Branch', 'address' => 'A', 'phone' => '1', 'status' => 'active',
        ]);
        $this->maker = User::create([
            'name' => 'Maker', 'phone' => '01711000011', 'password' => bcrypt('x'),
            'branch_id' => $this->branch->id, 'role' => 'manager', 'status' => 'active',
        ]);
        $this->checker = User::create([
            'name' => 'Checker', 'phone' => '01711000012', 'password' => bcrypt('x'),
            'branch_id' => $this->branch->id, 'role' => 'admin', 'status' => 'active',
        ]);
        $this->managerChecker = User::create([
            'name' => 'ManagerChecker', 'phone' => '01711000013', 'password' => bcrypt('x'),
            'branch_id' => $this->branch->id, 'role' => 'manager', 'status' => 'active',
        ]);
        $organization = Organization::where('is_legacy', true)->firstOrFail();
        app(OrganizationContext::class)->set($organization, OrganizationMembership::create([
            'organization_id' => $organization->id,
            'user_id' => $this->maker->id,
            'branch_id' => $this->branch->id,
            'application_role' => 'manager',
            'status' => 'active',
        ]));
    }

    private function lines(string $amount = '250'): array
    {
        return [
            ['account_id' => GlAccount::byCode('1010')->id, 'debit' => $amount, 'credit' => '0'],
            ['account_id' => GlAccount::byCode('4010')->id, 'debit' => '0', 'credit' => $amount],
        ];
    }

    private function draft()
    {
        return PostingService::createDraft($this->lines(), [
            'memo' => 'Manual adjustment',
            'branch_id' => $this->branch->id,
            'actor' => $this->maker,
        ]);
    }

    public function test_draft_creation_defers_number_and_period(): void
    {
        $je = $this->draft();

        $this->assertEquals('draft', $je->status);
        $this->assertNull($je->journal_number);
        $this->assertNull($je->period_id);
        $this->assertNull($je->posted_by);
        // Lines exist with full FX conversion from the start.
        $this->assertEquals(2, $je->lines()->count());
        $this->assertEquals('250.0000', (string) $je->lines()->where('debit', '>', 0)->first()->base_debit);
    }

    public function test_full_lifecycle_draft_submit_approve_posts_with_number_and_period(): void
    {
        $je = $this->draft();
        PostingService::submitDraft($je, $this->maker);
        $posted = PostingService::approveAndPost($je, $this->checker);

        $this->assertEquals('posted', $posted->status);
        $this->assertNotNull($posted->journal_number);
        $this->assertNotNull($posted->period_id);
        $this->assertEquals($this->checker->id, $posted->posted_by);
        $this->assertEquals($this->maker->id, $posted->submitted_by);
    }

    public function test_maker_cannot_check_own_journal(): void
    {
        $je = $this->draft();
        PostingService::submitDraft($je, $this->maker);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('checker cannot be the maker');
        PostingService::approveAndPost($je, $this->maker);
    }

    public function test_non_admin_checker_requires_designation(): void
    {
        $je = $this->draft();
        PostingService::submitDraft($je, $this->maker);

        try {
            PostingService::approveAndPost($je, $this->managerChecker);
            $this->fail('expected designation exception');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('designated journal checker', $e->getMessage());
        }

        DB::table('gl_checker_designations')->insert([
            'organization_id' => $je->organization_id,
            'user_id' => $this->managerChecker->id,
            'effective_from' => Carbon::now()->subDay(),
            'active' => true,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);

        $posted = PostingService::approveAndPost($je, $this->managerChecker);
        $this->assertEquals('posted', $posted->status);
    }

    public function test_expired_designation_does_not_authorize(): void
    {
        $je = $this->draft();
        PostingService::submitDraft($je, $this->maker);

        DB::table('gl_checker_designations')->insert([
            'organization_id' => $je->organization_id,
            'user_id' => $this->managerChecker->id,
            'effective_from' => Carbon::now()->subDays(10),
            'effective_to' => Carbon::now()->subDay(),
            'active' => true,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);

        $this->expectException(InvalidArgumentException::class);
        PostingService::approveAndPost($je, $this->managerChecker);
    }

    public function test_rejection_returns_to_draft_and_maker_can_correct_and_resubmit(): void
    {
        $je = $this->draft();
        PostingService::submitDraft($je, $this->maker);
        $rejected = PostingService::rejectDraft($je, $this->checker, 'Wrong expense account');

        $this->assertEquals('draft', $rejected->status);
        $this->assertEquals('Wrong expense account', $rejected->rejection_reason);

        $updated = PostingService::updateDraft($rejected, $this->lines('300'), [
            'memo' => 'Corrected',
            'actor' => $this->maker,
        ], $this->maker);
        $this->assertEquals('300.0000', (string) $updated->lines()->where('debit', '>', 0)->first()->debit);
        $this->assertNull($updated->rejection_reason);

        PostingService::submitDraft($updated, $this->maker);
        $posted = PostingService::approveAndPost($updated, $this->checker);
        $this->assertEquals('posted', $posted->status);
    }

    public function test_submitted_journal_cannot_be_edited(): void
    {
        $je = $this->draft();
        PostingService::submitDraft($je, $this->maker);

        $this->expectException(InvalidArgumentException::class);
        PostingService::updateDraft($je, $this->lines(), ['actor' => $this->maker], $this->maker);
    }

    public function test_unbalanced_draft_cannot_be_created(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not balanced');
        PostingService::createDraft([
            ['account_id' => GlAccount::byCode('1010')->id, 'debit' => '100', 'credit' => '0'],
            ['account_id' => GlAccount::byCode('4010')->id, 'debit' => '0', 'credit' => '99'],
        ], ['actor' => $this->maker]);
    }

    public function test_only_maker_can_submit(): void
    {
        $je = $this->draft();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only the maker');
        PostingService::submitDraft($je, $this->checker);
    }

    public function test_machine_posting_path_is_unaffected(): void
    {
        $je = PostingService::postManual($this->lines(), ['actor' => $this->maker]);

        $this->assertEquals('posted', $je->status);
        $this->assertNotNull($je->journal_number);
    }
}
