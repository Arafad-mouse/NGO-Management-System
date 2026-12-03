<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Disbursement;
use App\Services\DisbursementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

class DisbursementController extends Controller
{
    public function __construct(
        protected DisbursementService $service
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Disbursement::with([
            'contract.customer', 'contract.application', 'branch', 'requester', 'authorizer',
        ]);

        if (in_array($user->role, ['manager', 'staff'], true)) {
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
                $q->where('disbursement_number', 'LIKE', "%{$term}%")
                    ->orWhereHas('contract', function ($cq) use ($term) {
                        $cq->where('reference', 'LIKE', "%{$term}%")
                            ->orWhereHas('customer', function ($cust) use ($term) {
                                $cust->where('name', 'LIKE', "%{$term}%")
                                    ->orWhere('customer_code', 'LIKE', "%{$term}%")
                                    ->orWhere('phone', 'LIKE', "%{$term}%");
                            });
                    });
            });
        }

        $items = $query->orderBy('id', 'desc')->paginate($request->query('per_page', 50));

        return response()->json([
            'success' => true,
            'data' => $items->items(),
            'meta' => [
                'currentPage' => $items->currentPage(),
                'lastPage' => $items->lastPage(),
                'total' => $items->total(),
            ],
        ]);
    }

    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Disbursement::query()->whereHas('contract');

        if (in_array($user->role, ['manager', 'staff'], true)) {
            $query->where('branch_id', $user->branch_id);
        } elseif ($request->filled('branch_id')) {
            $query->where('branch_id', $request->query('branch_id'));
        }

        $approvedAwaiting = $query->clone()
            ->where('status', 'pending_verification')->count();

        $today = now('Asia/Dhaka')->toDateString();
        $monthStart = now('Asia/Dhaka')->startOfMonth()->toDateString();

        return response()->json([
            'success' => true,
            'data' => [
                'pendingVerification' => $approvedAwaiting,
                'authorized' => $query->clone()->where('status', 'authorized')->count(),
                'disbursedToday' => $query->clone()->where('status', 'completed')->whereDate('completed_at', $today)->count(),
                'disbursedThisMonth' => $query->clone()->where('status', 'completed')->whereDate('completed_at', '>=', $monthStart)->count(),
                'failedOrCancelled' => $query->clone()->whereIn('status', ['failed', 'cancelled'])->count(),
                'totalDisbursedAmount' => (string) $query->clone()->where('status', 'completed')->sum('amount'),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'financing_application_id' => 'required|exists:financing_applications,id',
            'principal_amount' => 'required|numeric|min:1',
            'profit_amount' => 'nullable|numeric|min:0',
            'total_payable_amount' => 'required|numeric|min:0',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'number_of_installments' => 'nullable|integer|min:1|max:520',
            'frequency' => 'nullable|in:weekly,biweekly,monthly',
            'payment_channel' => 'nullable|in:cash,bank,mobile_banking,other',
            'payment_reference' => 'nullable|string|max:100',
            'idempotency_key' => 'nullable|string|max:64',
        ]);

        try {
            $disbursement = $this->service->request($validated, $request->user());
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Disbursement requested and pending verification.',
            'data' => $disbursement,
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $disbursement = Disbursement::with([
            'contract.customer', 'contract.application', 'contract.loan.installments',
            'branch', 'requester', 'authorizer',
        ])->findOrFail($id);

        Gate::authorize('view', $disbursement);

        return response()->json(['success' => true, 'data' => $disbursement]);
    }

    public function authorize(Request $request, int $id): JsonResponse
    {
        $disbursement = Disbursement::findOrFail($id);
        Gate::authorize('authorize', $disbursement);

        try {
            $disbursement = $this->service->authorize($disbursement, $request->user());
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'message' => 'Disbursement authorized.', 'data' => $disbursement]);
    }

    public function execute(Request $request, int $id): JsonResponse
    {
        $disbursement = Disbursement::findOrFail($id);
        Gate::authorize('execute', $disbursement);

        try {
            $disbursement = $this->service->execute($disbursement, $request->user());
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Disbursement completed; contract activated and ledger updated.',
            'data' => $disbursement,
        ]);
    }

    public function fail(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['reason' => 'required|string|max:500']);
        $disbursement = Disbursement::findOrFail($id);
        Gate::authorize('fail', $disbursement);

        try {
            $disbursement = $this->service->fail($disbursement, $request->user(), $validated['reason']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'message' => 'Disbursement marked as failed.', 'data' => $disbursement]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['reason' => 'required|string|max:500']);
        $disbursement = Disbursement::findOrFail($id);
        Gate::authorize('cancel', $disbursement);

        try {
            $disbursement = $this->service->cancel($disbursement, $request->user(), $validated['reason']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'message' => 'Disbursement cancelled.', 'data' => $disbursement]);
    }
}
