<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\RecoveryActivity;
use App\Services\LoanBalanceService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ArrearsController extends Controller
{
    /**
     * Overdue installments with computed aging. Status columns are not relied on —
     * an installment is overdue when its due date has passed with money remaining.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $today = Carbon::now('Asia/Dhaka')->toDateString();

        $query = LoanInstallment::with([
            'loan.customer', 'loan.branch', 'loan.staff', 'loan.contract',
        ])
            ->where('due_date', '<', $today)
            ->whereHas('loan', fn ($q) => $q->whereIn('status', ['active', 'overdue']));

        if (in_array($user->role, ['manager', 'staff'], true)) {
            $query->whereHas('loan', fn ($q) => $q->where('branch_id', $user->branch_id));
        } elseif ($request->filled('branch_id')) {
            $query->whereHas('loan', fn ($q) => $q->where('branch_id', $request->query('branch_id')));
        }

        if ($request->filled('bucket')) {
            $this->applyBucket($query, (string) $request->query('bucket'), $today);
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

        $data = collect($installments->items())->map(function ($inst) use ($today) {
            $loan = $inst->loan;
            $remaining = LoanBalanceService::getInstallmentRemaining($inst);
            if (bccomp($remaining, '0.00', 2) <= 0) {
                return null;
            }
            $daysOverdue = (int) Carbon::parse($inst->due_date)->diffInDays(Carbon::parse($today));

            return [
                'installmentId' => $inst->id,
                'installmentNo' => $inst->installment_number,
                'dueDate' => $inst->due_date?->format('Y-m-d'),
                'daysOverdue' => $daysOverdue,
                'agingBucket' => $this->bucketFor($daysOverdue),
                'expectedAmount' => (string) $inst->expected_amount,
                'paidAmount' => LoanBalanceService::getInstallmentPaid($inst),
                'outstandingAmount' => $remaining,
                'status' => $inst->status,
                'loanId' => $loan->id,
                'loanNumber' => $loan->loan_number,
                'product' => $loan->product ?? 'standard',
                'contractReference' => $loan->contract?->reference,
                'customerId' => $loan->customer_id,
                'customerName' => $loan->customer?->name,
                'customerCode' => $loan->customer?->customer_code,
                'phone' => $loan->customer?->phone,
                'branchId' => $loan->branch_id,
                'branchName' => $loan->branch?->name,
                'assignedOfficerId' => $loan->staff_id,
                'assignedOfficerName' => $loan->staff?->name,
            ];
        })->filter()->values();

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
        $today = Carbon::now('Asia/Dhaka');

        $query = LoanInstallment::with('loan')
            ->where('due_date', '<', $today->toDateString())
            ->whereHas('loan', fn ($q) => $q->whereIn('status', ['active', 'overdue']));

        if (in_array($user->role, ['manager', 'staff'], true)) {
            $query->whereHas('loan', fn ($q) => $q->where('branch_id', $user->branch_id));
        } elseif ($request->filled('branch_id')) {
            $query->whereHas('loan', fn ($q) => $q->where('branch_id', $request->query('branch_id')));
        }

        $buckets = ['1-30' => '0.00', '31-60' => '0.00', '61-90' => '0.00', '90+' => '0.00'];
        $counts = array_fill_keys(array_keys($buckets), 0);
        $contracts = [];
        $customers = [];

        foreach ($query->get() as $inst) {
            $remaining = LoanBalanceService::getInstallmentRemaining($inst);
            if (bccomp($remaining, '0.00', 2) <= 0) {
                continue;
            }
            $days = (int) Carbon::parse($inst->due_date)->diffInDays($today);
            $bucket = $this->bucketFor($days);
            $buckets[$bucket] = bcadd($buckets[$bucket], $remaining, 2);
            $counts[$bucket]++;
            $contracts[$inst->loan_id] = true;
            $customers[$inst->loan->customer_id] = true;
        }

        return response()->json([
            'success' => true,
            'data' => [
                'totalOverdueAmount' => number_format(array_sum(array_map('floatval', $buckets)), 2, '.', ''),
                'overdueContracts' => count($contracts),
                'overdueCustomers' => count($customers),
                'overdueInstallments' => array_sum($counts),
                'aging' => [
                    '1-30' => ['amount' => $buckets['1-30'], 'count' => $counts['1-30']],
                    '31-60' => ['amount' => $buckets['31-60'], 'count' => $counts['31-60']],
                    '61-90' => ['amount' => $buckets['61-90'], 'count' => $counts['61-90']],
                    '90+' => ['amount' => $buckets['90+'], 'count' => $counts['90+']],
                ],
            ],
        ]);
    }

    public function activities(Request $request, int $loanId): JsonResponse
    {
        $loan = Loan::findOrFail($loanId);
        Gate::authorize('view', $loan);

        $activities = RecoveryActivity::with(['officer', 'creator', 'installment'])
            ->where('loan_id', $loan->id)
            ->orderBy('created_at', 'desc')
            ->paginate($request->query('per_page', 50));

        return response()->json([
            'success' => true,
            'data' => $activities->items(),
            'meta' => [
                'currentPage' => $activities->currentPage(),
                'lastPage' => $activities->lastPage(),
                'total' => $activities->total(),
            ],
        ]);
    }

    public function storeActivity(Request $request, int $loanId): JsonResponse
    {
        $validated = $request->validate([
            'type' => 'required|in:call,visit,note,promise_to_pay',
            'notes' => 'nullable|string|max:2000',
            'loan_installment_id' => 'nullable|exists:loan_installments,id',
            'promised_amount' => 'nullable|numeric|min:0',
            'promised_date' => 'nullable|date',
            'follow_up_at' => 'nullable|date',
            'assigned_officer_id' => 'nullable|exists:users,id',
            'status' => 'nullable|in:open,kept,broken,closed',
        ]);

        $loan = Loan::findOrFail($loanId);
        Gate::authorize('view', $loan);

        if (isset($validated['loan_installment_id'])
            && (int) LoanInstallment::findOrFail($validated['loan_installment_id'])->loan_id !== (int) $loan->id) {
            return response()->json(['success' => false, 'message' => 'Installment does not belong to this loan.'], 422);
        }

        $activity = RecoveryActivity::create([
            ...$validated,
            'loan_id' => $loan->id,
            'branch_id' => $loan->branch_id,
            'created_by' => $request->user()->id,
        ]);

        return response()->json(['success' => true, 'data' => $activity], 201);
    }

    private function bucketFor(int $daysOverdue): string
    {
        return match (true) {
            $daysOverdue <= 30 => '1-30',
            $daysOverdue <= 60 => '31-60',
            $daysOverdue <= 90 => '61-90',
            default => '90+',
        };
    }

    private function applyBucket($query, string $bucket, string $today): void
    {
        [$min, $max] = match ($bucket) {
            '1-30' => [1, 30],
            '31-60' => [31, 60],
            '61-90' => [61, 90],
            '90+' => [91, 99999],
            default => [1, 99999],
        };
        $query->whereBetween('due_date', [
            Carbon::parse($today)->subDays($max)->toDateString(),
            Carbon::parse($today)->subDays($min)->toDateString(),
        ]);
    }
}
