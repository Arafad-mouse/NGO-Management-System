<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\StaffResource;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SequenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class StaffController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = User::with('branch')->whereIn('role', ['admin', 'manager', 'staff']);

        if (in_array($user->role, ['manager', 'staff'], true)) {
            $query->where('branch_id', $user->branch_id);
        } elseif ($request->filled('branch_id')) {
            $query->where('branch_id', $request->query('branch_id'));
        }

        if ($request->filled('role')) {
            $query->where('role', $request->query('role'));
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
            'data'    => StaffResource::collection($staffList),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name'       => 'required|string|max:100',
            'phone'      => 'required|string|max:30|unique:users,phone',
            'email'      => 'nullable|email|max:100|unique:users,email',
            'password'   => 'required|string|min:6',
            'branch_id'  => 'nullable|exists:branches,id',
            'role'       => 'required|in:admin,manager,staff',
            'staff_code' => 'nullable|string|max:20|unique:users,staff_code',
        ]);

        $user = $request->user();

        // Managers may only appoint staff into their own branch and cannot appoint admins.
        if (!$user->isAdmin()) {
            abort_if($validated['role'] === 'admin', 403);
            $validated['branch_id'] = $user->branch_id;
        }

        if (empty($validated['staff_code'])) {
            $validated['staff_code'] = 'STF-' . str_pad((string) DB::transaction(fn() => SequenceService::next('staff_code')), 3, '0', STR_PAD_LEFT);
        }

        $validated['password'] = Hash::make($validated['password']);
        $validated['status'] = 'active';

        $staff = User::create($validated);

        AuditLogger::record($user, 'staff.created', $staff, null, $staff->only(['name', 'phone', 'role', 'branch_id']));

        return response()->json([
            'success' => true,
            'message' => 'Staff appointed successfully.',
            'data'    => new StaffResource($staff->load('branch')),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $staff = User::with(['branch', 'assignedCustomers'])->findOrFail($id);

        return response()->json([
            'success' => true,
            'data'    => new StaffResource($staff),
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $staff = User::findOrFail($id);

        $validated = $request->validate([
            'name'      => 'sometimes|required|string|max:100',
            'phone'     => 'sometimes|required|string|max:30|unique:users,phone,' . $staff->id,
            'email'     => 'nullable|email|max:100|unique:users,email,' . $staff->id,
            'branch_id' => 'nullable|exists:branches,id',
            'role'      => 'sometimes|required|in:admin,manager,staff',
            'status'    => 'sometimes|required|in:active,inactive',
        ]);

        $user = $request->user();

        // Managers: own-branch staff only, no admin escalation, no cross-branch moves.
        if (!$user->isAdmin()) {
            abort_if($staff->branch_id !== $user->branch_id, 403);
            abort_if(($validated['role'] ?? null) === 'admin', 403);
            abort_if(isset($validated['branch_id']) && $validated['branch_id'] !== $user->branch_id, 403);
        }

        if ($request->filled('password')) {
            $validated['password'] = Hash::make($request->password);
        }

        $old = $staff->only(['name', 'phone', 'role', 'branch_id', 'status']);
        $staff->update($validated);

        AuditLogger::record($user, 'staff.updated', $staff, $old, $validated);

        return response()->json([
            'success' => true,
            'message' => 'Staff updated successfully.',
            'data'    => new StaffResource($staff->load('branch')),
        ]);
    }
}
