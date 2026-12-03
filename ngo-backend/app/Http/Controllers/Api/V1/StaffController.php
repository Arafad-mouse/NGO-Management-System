<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\StaffResource;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SequenceService;
use App\Support\OrganizationContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class StaffController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $organizationId = app(OrganizationContext::class)->id();
        abort_unless($organizationId !== null, 403);

        $membershipQuery = fn (Builder|Relation $query): Builder|Relation => $query
            ->where('organization_id', $organizationId)
            ->whereIn('status', ['active', 'suspended']);
        $query = User::query()
            ->whereHas('organizationMemberships', fn (Builder $membership): Builder => $membershipQuery($membership)
                ->whereIn('application_role', ['owner', 'admin', 'manager', 'staff', 'member']))
            ->with(['organizationMemberships' => fn (Relation $membership): Relation => $membershipQuery($membership)->with('branch')]);

        if (in_array($user->role, ['manager', 'staff'], true)) {
            $query->whereHas('organizationMemberships', fn (Builder $membership): Builder => $membershipQuery($membership)
                ->where('branch_id', $user->branch_id));
        } elseif ($request->filled('branch_id')) {
            $query->whereHas('organizationMemberships', fn (Builder $membership): Builder => $membershipQuery($membership)
                ->where('branch_id', $request->query('branch_id')));
        }

        if ($request->filled('role')) {
            $requestedRole = $request->query('role');
            $applicationRoles = $requestedRole === 'admin' ? ['owner', 'admin'] : [$requestedRole];
            $query->whereHas('organizationMemberships', fn (Builder $membership): Builder => $membershipQuery($membership)
                ->whereIn('application_role', $applicationRoles));
        }

        if ($request->filled('search')) {
            $term = $request->query('search');
            $query->where(function ($q) use ($term) {
                $q->where('name', 'LIKE', "%{$term}%")
                    ->orWhere('phone', 'LIKE', "%{$term}%")
                    ->orWhere('staff_code', 'LIKE', "%{$term}%")
                    ->orWhere('email', 'LIKE', "%{$term}%");
            });
        }

        $staffList = $query->orderBy('id', 'asc')->get();

        return response()->json([
            'success' => true,
            'data' => StaffResource::collection($staffList),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (auth('clerk')->check()) {
            return response()->json([
                'success' => false,
                'code' => 'CLERK_INVITATION_REQUIRED',
                'message' => 'Invite staff through the Clerk organization controls.',
            ], 409);
        }

        $organizationId = app(OrganizationContext::class)->id();
        abort_unless($organizationId !== null, 403);
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'phone' => 'required|string|max:30|unique:users,phone',
            'email' => 'nullable|email|max:100|unique:users,email',
            'password' => 'required|string|min:6',
            'branch_id' => ['nullable', Rule::exists('branches', 'id')->where('organization_id', $organizationId)],
            'role' => 'required|in:admin,manager,staff',
            'staff_code' => 'nullable|string|max:20|unique:users,staff_code',
        ]);

        $user = $request->user();

        // Managers may only appoint staff into their own branch and cannot appoint admins.
        if (! $user->isAdmin()) {
            abort_if($validated['role'] === 'admin', 403);
            $validated['branch_id'] = $user->branch_id;
        }

        if (empty($validated['staff_code'])) {
            $validated['staff_code'] = 'STF-'.str_pad((string) DB::transaction(fn () => SequenceService::next('staff_code')), 3, '0', STR_PAD_LEFT);
        }

        $validated['password'] = Hash::make($validated['password']);
        $validated['status'] = 'active';

        $staff = User::create($validated);
        OrganizationMembership::create([
            'organization_id' => $organizationId,
            'user_id' => $staff->id,
            'application_role' => $validated['role'],
            'branch_id' => $validated['branch_id'] ?? null,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        $staff->load([
            'organizationMemberships' => fn (Relation $membership): Relation => $membership
                ->where('organization_id', $organizationId)
                ->where('status', 'active')
                ->with('branch'),
        ]);

        AuditLogger::record($user, 'staff.created', $staff, null, $staff->only(['name', 'phone', 'role', 'branch_id']));

        return response()->json([
            'success' => true,
            'message' => 'Staff appointed successfully.',
            'data' => new StaffResource($staff),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $staff = $this->findCurrentOrganizationStaff($id, ['assignedCustomers']);

        return response()->json([
            'success' => true,
            'data' => new StaffResource($staff),
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $organizationId = app(OrganizationContext::class)->id();
        abort_unless($organizationId !== null, 403);
        $staff = $this->findCurrentOrganizationStaff($id);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:100',
            'phone' => 'sometimes|required|string|max:30|unique:users,phone,'.$staff->id,
            'email' => 'nullable|email|max:100|unique:users,email,'.$staff->id,
            'branch_id' => ['nullable', Rule::exists('branches', 'id')->where('organization_id', $organizationId)],
            'role' => 'sometimes|required|in:admin,manager,staff',
            'status' => 'sometimes|required|in:active,inactive',
        ]);

        $user = $request->user();

        // Managers: own-branch staff only, no admin escalation, no cross-branch moves.
        if (! $user->isAdmin()) {
            abort_if((int) $staff->branch_id !== (int) $user->branch_id, 403);
            abort_if(($validated['role'] ?? null) === 'admin', 403);
            abort_if(isset($validated['branch_id']) && (int) $validated['branch_id'] !== (int) $user->branch_id, 403);
        }

        if ($request->filled('password')) {
            $validated['password'] = Hash::make($request->password);
        }

        $existingMembership = $staff->currentOrganizationMembership();
        $old = [
            'name' => $staff->name,
            'phone' => $staff->phone,
            'role' => $staff->role,
            'branch_id' => $staff->branch_id,
            'status' => $existingMembership?->status === 'active' ? 'active' : 'inactive',
        ];
        $auditChanges = $validated;
        $membershipUpdates = [];
        if (array_key_exists('role', $validated)) {
            $membershipUpdates['application_role'] = $validated['role'];
        }
        if (array_key_exists('branch_id', $validated)) {
            $membershipUpdates['branch_id'] = $validated['branch_id'];
        }
        if (array_key_exists('status', $validated)) {
            $membershipUpdates['status'] = $validated['status'] === 'active' ? 'active' : 'suspended';
            $auditChanges['status'] = $validated['status'];
            unset($validated['status']);
        }
        $staff->update($validated);
        $staff->currentOrganizationMembership()->update($membershipUpdates);
        $staff->load([
            'organizationMemberships' => fn (Relation $membership): Relation => $membership
                ->where('organization_id', $organizationId)
                ->whereIn('status', ['active', 'suspended'])
                ->with('branch'),
        ]);

        AuditLogger::record($user, 'staff.updated', $staff, $old, $auditChanges);

        return response()->json([
            'success' => true,
            'message' => 'Staff updated successfully.',
            'data' => new StaffResource($staff),
        ]);
    }

    /**
     * @param  array<int, string>  $with
     */
    private function findCurrentOrganizationStaff(int $id, array $with = []): User
    {
        $organizationId = app(OrganizationContext::class)->id();
        abort_unless($organizationId !== null, 403);

        return User::query()
            ->whereHas('organizationMemberships', fn (Builder $membership): Builder => $membership
                ->where('organization_id', $organizationId)
                ->whereIn('status', ['active', 'suspended'])
                ->whereIn('application_role', ['owner', 'admin', 'manager', 'staff', 'member']))
            ->with(array_merge($with, [
                'organizationMemberships' => fn (Relation $membership): Relation => $membership
                    ->where('organization_id', $organizationId)
                    ->whereIn('status', ['active', 'suspended'])
                    ->with('branch'),
            ]))
            ->findOrFail($id);
    }
}
