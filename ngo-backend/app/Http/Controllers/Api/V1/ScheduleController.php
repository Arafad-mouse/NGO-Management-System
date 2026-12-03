<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\LoanInstallment;
use App\Services\LoanBalanceService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ScheduleController extends Controller
{
    /**
     * Aggregate repayment schedule across all loans (contract-linked and walk-in).
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = LoanInstallment::with([
            'loan.customer', 'loan.branch', 'loan.contract',
        ]);

        if (in_array($user->role, ['manager', 'staff'], true)) {
            $query->whereHas('loan', fn ($q) => $q->where('branch_id', $user->branch_id));
        } elseif ($request->filled('branch_id')) {
            $query->whereHas('loan', fn ($q) => $q->where('branch_id', $request->query('branch_id')));
        }

        if ($request->filled('status')) {
            $statuses = array_filter(explode(',', (string) $request->query('status')));
            $query->whereIn('status', $statuses);
        }

        if ($request->filled('product')) {
            $query->whereHas('loan', fn ($q) => $q->where('product', $request->query('product')));
        }

        if ($request->filled('due_from')) {
            $query->where('due_date', '>=', $request->query('due_from'));
        }
        if ($request->filled('due_to')) {
            $query->where('due_date', '<=', $request->query('due_to'));
        }

        if ($request->filled('search')) {
            $term = $request->query('search');
            $query->whereHas('loan', function ($q) use ($term) {
                $q->where('loan_number', 'LIKE', "%{$term}%")
                    ->orWhereHas('customer', function ($cq) use ($term) {
                        $cq->where('name', 'LIKE', "%{$term}%")
                            ->orWhere('customer_code', 'LIKE', "%{$term}%")
                            ->orWhere('phone', 'LIKE', "%{$term}%");
                    });
            });
        }

        $installments = $query->orderBy('due_date', 'asc')->paginate($request->query('per_page', 50));

        $data = collect($installments->items())->map(function ($inst) {
            $loan = $inst->loan;

            return [
                'installmentId' => $inst->id,
                'installmentNo' => $inst->installment_number,
                'dueDate' => $inst->due_date?->format('Y-m-d'),
                'expectedAmount' => (string) $inst->expected_amount,
                'paidAmount' => LoanBalanceService::getInstallmentPaid($inst),
                'remainingAmount' => LoanBalanceService::getInstallmentRemaining($inst),
                'status' => $inst->status,
                'paidAt' => $inst->paid_at?->toIso8601String(),
                'loanId' => $loan->id,
                'loanNumber' => $loan->loan_number,
                'product' => $loan->product ?? 'standard',
                'contractReference' => $loan->contract?->reference,
                'customerId' => $loan->customer_id,
                'customerName' => $loan->customer?->name,
                'customerCode' => $loan->customer?->customer_code,
                'branchId' => $loan->branch_id,
                'branchName' => $loan->branch?->name,
                'outstanding' => (string) $loan->cached_outstanding,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $data,
            'meta' => [
                'currentPage' => $installments->currentPage(),
                'lastPage' => $installments->lastPage(),
                'total' => $installments->total(),
            ],
        ]);
    }

    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();
        $today = Carbon::now('Asia/Dhaka')->toDateString();

        $query = LoanInstallment::query()->whereHas('loan', function ($q) use ($user, $request) {
            if (in_array($user->role, ['manager', 'staff'], true)) {
                $q->where('branch_id', $user->branch_id);
            } elseif ($request->filled('branch_id')) {
                $q->where('branch_id', $request->query('branch_id'));
            }
        });

        return response()->json([
            'success' => true,
            'data' => [
                'totalInstallments' => (clone $query)->count(),
                'dueToday' => (clone $query)->where('due_date', $today)->whereIn('status', ['pending', 'partial', 'overdue'])->count(),
                'upcoming' => (clone $query)->where('due_date', '>', $today)->where('status', 'pending')->count(),
                'paid' => (clone $query)->where('status', 'paid')->count(),
                'partiallyPaid' => (clone $query)->where('status', 'partial')->count(),
                'outstanding' => (clone $query)->whereIn('status', ['pending', 'partial', 'overdue'])->count(),
            ],
        ]);
    }
}
