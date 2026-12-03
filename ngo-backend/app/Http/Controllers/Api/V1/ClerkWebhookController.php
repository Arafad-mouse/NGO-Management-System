<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\AccountingProvisioningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use JsonException;
use Svix\Exception\WebhookVerificationException;
use Svix\Webhook;
use Throwable;

class ClerkWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $secret = config('services.clerk.webhook_secret');
        if (! is_string($secret) || $secret === '') {
            return response()->json(['success' => false, 'code' => 'WEBHOOK_NOT_CONFIGURED'], 503);
        }

        $payload = $request->getContent();
        try {
            (new Webhook($secret))->verify($payload, [
                'svix-id' => (string) $request->header('svix-id'),
                'svix-timestamp' => (string) $request->header('svix-timestamp'),
                'svix-signature' => (string) $request->header('svix-signature'),
            ]);
            $event = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (WebhookVerificationException|JsonException $exception) {
            return response()->json(['success' => false, 'code' => 'INVALID_WEBHOOK'], 400);
        }

        $eventId = $request->header('svix-id');
        $eventType = $event['type'] ?? null;
        if (
            ! is_string($eventId)
            || $eventId === ''
            || strlen($eventId) > 255
            || ! is_string($eventType)
            || strlen($eventType) > 120
            || ! is_array($event['data'] ?? null)
        ) {
            return response()->json(['success' => false, 'code' => 'INVALID_WEBHOOK'], 400);
        }

        try {
            $isDuplicate = DB::transaction(function () use ($eventId, $eventType, $event): bool {
                DB::table('clerk_webhook_events')->insertOrIgnore([
                    'event_id' => $eventId,
                    'event_type' => $eventType,
                    'status' => 'pending',
                    'attempts' => 0,
                    'processed_at' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $storedEvent = DB::table('clerk_webhook_events')
                    ->where('event_id', $eventId)
                    ->lockForUpdate()
                    ->first();

                if ($storedEvent->status === 'processed') {
                    return true;
                }

                DB::table('clerk_webhook_events')
                    ->where('event_id', $eventId)
                    ->update([
                        'event_type' => $eventType,
                        'status' => 'processing',
                        'attempts' => DB::raw('attempts + 1'),
                        'last_error' => null,
                        'updated_at' => now(),
                    ]);

                $this->synchronize($eventType, $event['data']);

                DB::table('clerk_webhook_events')
                    ->where('event_id', $eventId)
                    ->update([
                        'status' => 'processed',
                        'processed_at' => now(),
                        'updated_at' => now(),
                    ]);

                return false;
            });
        } catch (Throwable $exception) {
            DB::table('clerk_webhook_events')->insertOrIgnore([
                'event_id' => $eventId,
                'event_type' => $eventType,
                'status' => 'failed',
                'attempts' => 0,
                'last_error' => $exception::class,
                'processed_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('clerk_webhook_events')
                ->where('event_id', $eventId)
                ->increment('attempts', 1, [
                    'status' => 'failed',
                    'last_error' => $exception::class,
                    'updated_at' => now(),
                ]);
            Log::error('Clerk webhook synchronization failed.', [
                'event_id' => $eventId,
                'event_type' => $eventType,
                'exception' => $exception::class,
            ]);

            if (
                in_array($eventType, ['organization.created', 'organization.updated'], true)
                && is_string($event['data']['id'] ?? null)
                && is_string($event['data']['name'] ?? null)
            ) {
                $organization = Organization::firstOrCreate(
                    ['clerk_organization_id' => $event['data']['id']],
                    ['name' => $event['data']['name'], 'primary_currency' => 'SLSH']
                );
                $organization->update(['accounting_status' => 'failed']);
            }

            return response()->json(['success' => false, 'code' => 'SYNC_RETRY_REQUIRED'], 500);
        }

        return response()->json(['success' => true, 'duplicate' => $isDuplicate]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function synchronize(string $eventType, array $data): void
    {
        if (in_array($eventType, ['user.created', 'user.updated'], true)) {
            $clerkUserId = $data['id'] ?? null;
            if (! is_string($clerkUserId)) {
                throw new \RuntimeException('User event is missing its Clerk user ID.');
            }

            $name = trim(($data['first_name'] ?? '').' '.($data['last_name'] ?? ''));
            $email = collect($data['email_addresses'] ?? [])
                ->firstWhere('id', $data['primary_email_address_id'] ?? null)['email_address'] ?? null;
            $phone = collect($data['phone_numbers'] ?? [])
                ->firstWhere('id', $data['primary_phone_number_id'] ?? null)['phone_number'] ?? null;
            $user = User::firstOrNew(['clerk_user_id' => $clerkUserId]);
            $user->name = $name !== '' ? $name : ($user->name ?: 'Easy MFI user');
            $emailIsTaken = is_string($email) && User::where('email', $email)
                ->when($user->exists, fn ($query) => $query->whereKeyNot($user->getKey()))
                ->exists();
            $phoneIsTaken = is_string($phone) && User::where('phone', $phone)
                ->when($user->exists, fn ($query) => $query->whereKeyNot($user->getKey()))
                ->exists();
            if (is_string($email) && ! $emailIsTaken && (! $user->email || $user->email === $email)) {
                $user->email = $email;
            }
            if (is_string($phone) && ! $phoneIsTaken && (! $user->phone || $user->phone === $phone)) {
                $user->phone = $phone;
            }
            if (($data['banned'] ?? false) === true) {
                $user->status = 'inactive';
            } elseif (! $user->exists) {
                $user->status = 'active';
            }
            $user->save();

            return;
        }

        if ($eventType === 'user.deleted') {
            $clerkUserId = $data['id'] ?? null;
            if (! is_string($clerkUserId)) {
                throw new \RuntimeException('User deletion event is missing its Clerk user ID.');
            }

            $user = User::where('clerk_user_id', $clerkUserId)->first();
            if ($user) {
                $user->update(['status' => 'inactive']);
                OrganizationMembership::where('user_id', $user->id)->update(['status' => 'revoked']);
            }

            return;
        }

        if (in_array($eventType, ['organization.created', 'organization.updated'], true)) {
            $clerkOrganizationId = $data['id'] ?? null;
            if (! is_string($clerkOrganizationId) || ! is_string($data['name'] ?? null)) {
                throw new \RuntimeException('Organization event is missing required identity data.');
            }

            $organization = Organization::updateOrCreate(
                ['clerk_organization_id' => $clerkOrganizationId],
                ['name' => $data['name']]
            );
            app(AccountingProvisioningService::class)->provision($organization);

            return;
        }

        if ($eventType === 'organization.deleted') {
            $clerkOrganizationId = $data['id'] ?? null;
            if (! is_string($clerkOrganizationId)) {
                throw new \RuntimeException('Organization deletion event is missing its Clerk organization ID.');
            }

            Organization::where('clerk_organization_id', $clerkOrganizationId)
                ->update(['status' => 'suspended']);

            return;
        }

        if (in_array($eventType, [
            'organizationMembership.created',
            'organizationMembership.updated',
            'organizationMembership.deleted',
        ], true)) {
            $clerkOrganizationId = $data['organization']['id'] ?? null;
            $clerkUserId = $data['public_user_data']['user_id'] ?? null;
            if (! is_string($clerkOrganizationId) || ! is_string($clerkUserId) || ! is_string($data['id'] ?? null)) {
                throw new \RuntimeException('Organization membership event is missing required identity data.');
            }

            $organization = Organization::where('clerk_organization_id', $clerkOrganizationId)->first();
            if (! $organization) {
                throw new RuntimeException('Organization event arrived before organization synchronization.');
            }

            $user = User::firstOrCreate(
                ['clerk_user_id' => $clerkUserId],
                [
                    'name' => trim(($data['public_user_data']['first_name'] ?? '').' '.($data['public_user_data']['last_name'] ?? '')) ?: 'Easy MFI user',
                    'role' => 'staff',
                    'status' => 'active',
                ]
            );
            $deleted = $eventType === 'organizationMembership.deleted';
            $clerkRole = is_string($data['role'] ?? null) ? $data['role'] : 'org:member';
            $existingMembership = OrganizationMembership::where('organization_id', $organization->id)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();
            $existingRole = $existingMembership?->application_role;
            $applicationRole = match (true) {
                $deleted => 'member',
                $clerkRole === 'org:admin' => $existingRole === 'owner' ? 'owner' : 'admin',
                $clerkRole === 'org:member' && $existingMembership?->clerk_role === 'org:admin' => 'member',
                $clerkRole === 'org:member' && is_string($existingRole) => $existingRole,
                default => 'member',
            };
            $membershipStatus = match (true) {
                $deleted => 'revoked',
                $eventType === 'organizationMembership.created' => 'active',
                $existingMembership !== null => $existingMembership->status,
                default => 'active',
            };

            OrganizationMembership::updateOrCreate(
                ['organization_id' => $organization->id, 'user_id' => $user->id],
                [
                    'clerk_membership_id' => $data['id'] ?? null,
                    'clerk_role' => $clerkRole,
                    'application_role' => $applicationRole,
                    'status' => $membershipStatus,
                    'joined_at' => $deleted
                        ? null
                        : ($existingMembership?->status === 'active' ? $existingMembership->joined_at : now()),
                ]
            );
        }
    }
}
