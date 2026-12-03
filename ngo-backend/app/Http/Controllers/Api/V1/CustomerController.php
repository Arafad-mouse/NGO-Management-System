<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerResource;
use App\Models\Customer;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class CustomerController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Customer::with(['branch', 'staff', 'savingsAccount', 'activeLoan']);

        if ($user->isCustomer()) {
            $query->where('user_id', $user->id);
        } elseif (in_array($user->role, ['manager', 'staff'], true)) {
            $query->where('branch_id', $user->branch_id);
        } elseif ($request->filled('branch_id')) {
            $query->where('branch_id', $request->query('branch_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('search')) {
            $term = $request->query('search');
            $query->where(function ($q) use ($term) {
                $q->where('name', 'LIKE', "%{$term}%")
                    ->orWhere('name_bn', 'LIKE', "%{$term}%")
                    ->orWhere('customer_code', 'LIKE', "%{$term}%")
                    ->orWhere('phone', 'LIKE', "%{$term}%")
                    ->orWhere('nid', 'LIKE', "%{$term}%");
            });
        }

        $customers = $query->orderBy('id', 'desc')->paginate($request->query('per_page', 50));

        return response()->json([
            'success' => true,
            'data' => CustomerResource::collection($customers->items()),
            'meta' => [
                'currentPage' => $customers->currentPage(),
                'lastPage' => $customers->lastPage(),
                'total' => $customers->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Use the customer registration workflow to submit KYC information.',
            'code' => 'KYC_REGISTRATION_REQUIRED',
        ], 422);
    }

    public function show(int $id): JsonResponse
    {
        $customer = Customer::with([
            'branch',
            'staff',
            'savingsAccount.transactions',
            'loans.installments',
            'collections' => fn ($q) => $q->orderBy('id', 'desc')->take(20),
        ])->findOrFail($id);

        Gate::authorize('view', $customer);

        return response()->json([
            'success' => true,
            'data' => new CustomerResource($customer),
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $customer = Customer::findOrFail($id);

        Gate::authorize('update', $customer);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:100',
            'name_bn' => 'nullable|string|max:100',
            'phone' => ['sometimes', 'required', 'string', 'max:30', Rule::unique('customers', 'phone')->where('organization_id', $customer->organization_id)->ignore($customer->id)],
            'alternate_phone' => 'nullable|string|max:30',
            'address' => 'sometimes|required|string',
            'occupation' => 'nullable|string|max:100',
            'emergency_contact' => 'nullable|string|max:100',
            'status' => 'sometimes|required|in:active,inactive,blacklisted',
        ]);

        $old = $customer->only(['name', 'phone', 'address', 'status']);
        $customer->update($validated);

        AuditLogger::record($request->user(), 'customer.updated', $customer, $old, $validated);

        return response()->json([
            'success' => true,
            'message' => 'Customer profile updated successfully.',
            'data' => new CustomerResource($customer->load(['branch', 'staff', 'savingsAccount'])),
        ]);
    }
}
