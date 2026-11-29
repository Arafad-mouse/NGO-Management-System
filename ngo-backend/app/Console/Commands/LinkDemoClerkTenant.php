<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class LinkDemoClerkTenant extends Command
{
    protected $signature = 'ngo:link-demo-clerk-tenant
        {--organization-id= : Clerk development organization ID}
        {--admin-user-id= : Clerk development user ID for the seeded admin}
        {--admin-membership-id= : Clerk membership ID for the seeded admin}
        {--staff-user-id= : Clerk development user ID for the seeded staff member}
        {--staff-membership-id= : Clerk membership ID for the seeded staff member}
        {--customer-user-id= : Clerk development user ID for Rahima}
        {--customer-membership-id= : Clerk membership ID for Rahima}
        {--apply : Apply the mapping after reviewing the default dry run}';

    protected $description = 'Link the three development Clerk identities to existing WE-INVEST seed records.';

    public function handle(): int
    {
        if (! $this->isSafeDatabaseTarget()) {
            $this->error('Refusing to run outside local PostgreSQL or isolated in-memory SQLite testing.');

            return self::FAILURE;
        }

        try {
            $ids = $this->clerkIds();
            $mapping = $this->resolveMapping($ids);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->table(
            ['Record', 'Local ID', 'Clerk ID', 'Application role'],
            [
                ['Organization WE-INVEST', $mapping['organization']->id, $ids['organization'], '-'],
                ['Admin', $mapping['users']['admin']->id, $ids['users']['admin'], 'owner'],
                ['Staff', $mapping['users']['staff']->id, $ids['users']['staff'], 'staff'],
                ['Customer Rahima', $mapping['users']['customer']->id, $ids['users']['customer'], 'customer'],
            ]
        );

        if (! $this->option('apply')) {
            $this->warn('Dry run only. No database rows changed; rerun with --apply after verifying this local PostgreSQL database.');

            return self::SUCCESS;
        }

        try {
            DB::transaction(function () use ($ids): void {
                $mapping = $this->resolveMapping($ids, lockForUpdate: true);
                $organization = $mapping['organization'];
                $organization->clerk_organization_id = $ids['organization'];
                $organization->save();

                $roles = [
                    'admin' => ['clerk_role' => 'org:admin', 'application_role' => 'owner'],
                    'staff' => ['clerk_role' => 'org:member', 'application_role' => 'staff'],
                    'customer' => ['clerk_role' => 'org:member', 'application_role' => 'customer'],
                ];
                $emails = [
                    'admin' => 'admin@asha.org',
                    'staff' => 'kamal@asha.org',
                    'customer' => 'rahima@gmail.com',
                ];

                foreach ($mapping['users'] as $key => $user) {
                    $user->clerk_user_id = $ids['users'][$key];
                    $user->email = $emails[$key];
                    $user->save();

                    $membership = $mapping['memberships'][$key];
                    $membership->clerk_membership_id = $ids['memberships'][$key];
                    $membership->clerk_role = $roles[$key]['clerk_role'];
                    $membership->application_role = $roles[$key]['application_role'];
                    $membership->branch_id ??= $user->getRawOriginal('branch_id');
                    $membership->save();
                }

                $mapping['customer_record']->user_id = $mapping['users']['customer']->id;
                $mapping['customer_record']->save();
            });
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Linked the Clerk development identities to the existing WE-INVEST rows. Financial, KYC, and customer records remain in PostgreSQL.');

        return self::SUCCESS;
    }

    private function isSafeDatabaseTarget(): bool
    {
        $connection = config('database.default');
        if (app()->environment('testing')) {
            return $connection === 'sqlite'
                && config('database.connections.sqlite.database') === ':memory:';
        }

        return app()->environment('local')
            && $connection === 'pgsql'
            && in_array(config('database.connections.pgsql.host'), ['127.0.0.1', 'localhost', '::1'], true);
    }

    /**
     * @return array{
     *   organization: string,
     *   users: array{admin: string, staff: string, customer: string},
     *   memberships: array{admin: string, staff: string, customer: string}
     * }
     */
    private function clerkIds(): array
    {
        $ids = [
            'organization' => $this->option('organization-id'),
            'users' => [
                'admin' => $this->option('admin-user-id'),
                'staff' => $this->option('staff-user-id'),
                'customer' => $this->option('customer-user-id'),
            ],
            'memberships' => [
                'admin' => $this->option('admin-membership-id'),
                'staff' => $this->option('staff-membership-id'),
                'customer' => $this->option('customer-membership-id'),
            ],
        ];
        $values = [
            $ids['organization'],
            ...array_values($ids['users']),
            ...array_values($ids['memberships']),
        ];

        foreach ($values as $value) {
            if (! is_string($value) || $value === '') {
                throw new RuntimeException('All Clerk organization, user, and membership IDs are required.');
            }
        }

        if (! str_starts_with($ids['organization'], 'org_')) {
            throw new RuntimeException('The organization ID must be a Clerk org_ ID.');
        }
        foreach ($ids['users'] as $userId) {
            if (! str_starts_with($userId, 'user_')) {
                throw new RuntimeException('User IDs must be Clerk user_ IDs.');
            }
        }
        foreach ($ids['memberships'] as $membershipId) {
            if (! str_starts_with($membershipId, 'orgmem_')) {
                throw new RuntimeException('Membership IDs must be Clerk orgmem_ IDs.');
            }
        }

        return $ids;
    }

    /**
     * @param  array{
     *   organization: string,
     *   users: array{admin: string, staff: string, customer: string},
     *   memberships: array{admin: string, staff: string, customer: string}
     * }  $ids
     * @return array{
     *   organization: Organization,
     *   users: array{admin: User, staff: User, customer: User},
     *   memberships: array{admin: OrganizationMembership, staff: OrganizationMembership, customer: OrganizationMembership},
     *   customer_record: Customer
     * }
     */
    private function resolveMapping(array $ids, bool $lockForUpdate = false): array
    {
        $organizations = Organization::query()
            ->where('name', 'WE-INVEST')
            ->where('is_legacy', true)
            ->when($lockForUpdate, fn ($query) => $query->lockForUpdate())
            ->get();
        if ($organizations->count() !== 1) {
            throw new RuntimeException('Expected exactly one legacy WE-INVEST organization; no rows were changed.');
        }

        $organization = $organizations->first();
        if ($organization->status !== 'active') {
            throw new RuntimeException('The legacy WE-INVEST organization is not active.');
        }
        if ($organization->clerk_organization_id && $organization->clerk_organization_id !== $ids['organization']) {
            throw new RuntimeException('The legacy WE-INVEST organization is already linked to a different Clerk organization.');
        }

        $users = [
            'admin' => $this->findSeededUser('01711-000001', 'admin', 'admin@asha.org', $ids['users']['admin'], $lockForUpdate),
            'staff' => $this->findSeededUser('01711-000002', 'staff', 'kamal@asha.org', $ids['users']['staff'], $lockForUpdate),
            'customer' => $this->findSeededUser('01712-345678', 'customer', 'rahima@gmail.com', $ids['users']['customer'], $lockForUpdate),
        ];
        $memberships = [];

        foreach ($users as $key => $user) {
            $rows = OrganizationMembership::query()
                ->where('organization_id', $organization->id)
                ->where('user_id', $user->id)
                ->when($lockForUpdate, fn ($query) => $query->lockForUpdate())
                ->get();
            if ($rows->count() !== 1) {
                throw new RuntimeException("Expected one existing {$key} membership in the legacy WE-INVEST organization.");
            }

            $membership = $rows->first();
            if ($membership->status !== 'active') {
                throw new RuntimeException("The existing {$key} membership is not active; refusing to reactivate it.");
            }
            if ($membership->clerk_membership_id && $membership->clerk_membership_id !== $ids['memberships'][$key]) {
                throw new RuntimeException("The existing {$key} membership is linked to a different Clerk membership.");
            }
            $expectedClerkRole = $key === 'admin' ? 'org:admin' : 'org:member';
            if ($membership->clerk_role && $membership->clerk_role !== $expectedClerkRole) {
                throw new RuntimeException("The existing {$key} membership has a different Clerk role.");
            }
            if ($membership->branch_id && (int) $membership->branch_id !== (int) $user->getRawOriginal('branch_id')) {
                throw new RuntimeException("The existing {$key} branch assignment differs from its seeded user record.");
            }
            $memberships[$key] = $membership;
        }

        $customerRows = Customer::query()
            ->where('organization_id', $organization->id)
            ->where('customer_code', 'CUS-1024')
            ->where('phone', '01712-345678')
            ->when($lockForUpdate, fn ($query) => $query->lockForUpdate())
            ->get();
        if ($customerRows->count() !== 1) {
            throw new RuntimeException('Expected exactly one seeded Rahima customer record.');
        }
        $customerRecord = $customerRows->first();
        if ($customerRecord->user_id && (int) $customerRecord->user_id !== (int) $users['customer']->id) {
            throw new RuntimeException('Rahima’s customer record is already linked to a different local user.');
        }

        return compact('organization', 'users', 'memberships') + ['customer_record' => $customerRecord];
    }

    private function findSeededUser(
        string $phone,
        string $role,
        string $email,
        string $clerkUserId,
        bool $lockForUpdate
    ): User {
        $users = User::query()
            ->where('phone', $phone)
            ->where('role', $role)
            ->when($lockForUpdate, fn ($query) => $query->lockForUpdate())
            ->get();
        if ($users->count() !== 1) {
            throw new RuntimeException("Expected exactly one seeded {$role} user with the configured demo phone.");
        }

        $user = $users->first();
        if ($user->status !== 'active') {
            throw new RuntimeException("The seeded {$role} user is not active.");
        }
        if ($user->clerk_user_id && $user->clerk_user_id !== $clerkUserId) {
            throw new RuntimeException("The seeded {$role} user is already linked to a different Clerk user.");
        }
        if ($user->email && $user->email !== $email) {
            throw new RuntimeException("The seeded {$role} email differs from its confirmed development identity.");
        }
        if (User::query()->where('email', $email)->where('id', '!=', $user->id)->exists()) {
            throw new RuntimeException("The confirmed {$role} email is already assigned to another local user.");
        }

        return $user;
    }
}
