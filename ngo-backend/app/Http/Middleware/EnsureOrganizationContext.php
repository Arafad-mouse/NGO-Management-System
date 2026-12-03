<?php

namespace App\Http\Middleware;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Support\OrganizationContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureOrganizationContext
{
    public function __construct(private OrganizationContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $claims = $request->attributes->get('clerk_claims');
        $clerkOrganizationId = $claims->org_id ?? null;

        if (app()->environment('testing') && $user && ! $clerkOrganizationId) {
            $organization = Organization::where('is_legacy', true)->first();
            if ($organization) {
                $membership = OrganizationMembership::firstOrCreate(
                    ['organization_id' => $organization->id, 'user_id' => $user->id],
                    [
                        'application_role' => $user->getRawOriginal('role') ?? 'member',
                        'branch_id' => $user->getRawOriginal('branch_id'),
                        'status' => 'active',
                    ]
                );
                $this->context->set($organization, $membership);
                $request->attributes->set('organization', $organization);

                return $next($request);
            }
        }

        if (auth('sanctum')->check() && $user) {
            $organization = Organization::where('is_legacy', true)->first();
            $membership = $organization
                ? OrganizationMembership::where('organization_id', $organization->id)
                    ->where('user_id', $user->id)
                    ->where('status', 'active')
                    ->first()
                : null;

            if (! $organization || ! $membership) {
                return response()->json(['success' => false, 'code' => 'LEGACY_MEMBERSHIP_REQUIRED'], 403);
            }

            $this->context->set($organization, $membership);
            $request->attributes->set('organization', $organization);

            return $next($request);
        }

        if (! $user || ! is_string($clerkOrganizationId)) {
            return response()->json(['success' => false, 'code' => 'ORGANIZATION_REQUIRED'], 403);
        }

        $organization = Organization::where('clerk_organization_id', $clerkOrganizationId)->first();
        if (! $organization || $organization->status !== 'active') {
            return response()->json(['success' => false, 'code' => 'ORGANIZATION_UNAVAILABLE'], 403);
        }

        $membership = OrganizationMembership::where('organization_id', $organization->id)
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->first();

        if (! $membership) {
            return response()->json(['success' => false, 'code' => 'ORGANIZATION_MEMBERSHIP_REQUIRED'], 403);
        }

        $this->context->set($organization, $membership);
        $request->attributes->set('organization', $organization);

        return $next($request);
    }
}
