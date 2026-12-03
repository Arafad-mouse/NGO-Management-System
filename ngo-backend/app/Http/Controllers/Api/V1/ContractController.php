<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\FinancingContract;
use App\Models\MurabahaProcurement;
use App\Services\AuditLogger;
use App\Services\MurabahaLifecycleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ContractController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = FinancingContract::with([
            'customer', 'branch', 'application', 'loan', 'disbursement', 'murabahaProcurement',
        ]);

        if ($user->isCustomer()) {
            $query->whereHas('customer', fn ($q) => $q->where('user_id', $user->id));
        } elseif (in_array($user->role, ['manager', 'staff'], true)) {
            $query->where('branch_id', $user->branch_id);
        } elseif ($request->filled('branch_id')) {
            $query->where('branch_id', $request->query('branch_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('product')) {
            $query->where('product', $request->query('product'));
        }

        if ($request->filled('search')) {
            $term = $request->query('search');
            $query->where(function ($q) use ($term) {
                $q->where('reference', 'LIKE', "%{$term}%")
                    ->orWhereHas('customer', function ($cq) use ($term) {
                        $cq->where('name', 'LIKE', "%{$term}%")
                            ->orWhere('customer_code', 'LIKE', "%{$term}%")
                            ->orWhere('phone', 'LIKE', "%{$term}%");
                    });
            });
        }

        $contracts = $query->orderBy('id', 'desc')->paginate($request->query('per_page', 50));

        return response()->json([
            'success' => true,
            'data' => $contracts->items(),
            'meta' => [
                'currentPage' => $contracts->currentPage(),
                'lastPage' => $contracts->lastPage(),
                'total' => $contracts->total(),
            ],
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $contract = FinancingContract::with([
            'customer', 'branch', 'application', 'disbursement.requester', 'disbursement.authorizer',
            'loan.installments.allocations', 'loan.staff', 'murabahaProcurement',
        ])->findOrFail($id);

        Gate::authorize('view', $contract);

        return response()->json(['success' => true, 'data' => $contract]);
    }

    /**
     * Upload ownership or possession evidence for a murabaha procurement.
     */
    public function uploadMurabahaEvidence(Request $request, int $id): JsonResponse
    {
        $contract = FinancingContract::findOrFail($id);
        Gate::authorize('view', $contract);

        $validated = $request->validate([
            'type' => ['required', Rule::in(['ownership', 'possession'])],
            'key' => ['required', 'string', 'max:60'],
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:10240'],
        ]);

        $procurement = MurabahaProcurement::where('financing_contract_id', $contract->id)->firstOrFail();
        abort_unless(in_array($procurement->status, ['pending', 'purchased'], true), 409,
            "Evidence cannot be changed once the procurement is {$procurement->status}.");

        $field = $validated['type'].'_evidence';
        $evidence = $procurement->{$field} ?? [];
        $path = $validated['file']->store("murabaha/{$contract->reference}", config('filesystems.kyc_disk'));
        $evidence[$validated['key']] = [
            'path' => $path,
            'name' => basename($validated['file']->getClientOriginalName()),
            'mime' => $validated['file']->getMimeType(),
            'uploaded_by' => $request->user()->id,
            'uploaded_at' => now()->toIso8601String(),
        ];
        $procurement->update([$field => $evidence]);

        AuditLogger::record($request->user(), 'murabaha.evidence_uploaded', $procurement, null, [
            'type' => $validated['type'], 'key' => $validated['key'],
        ]);

        return response()->json(['success' => true, 'data' => ['type' => $validated['type'], 'key' => $validated['key']]]);
    }

    /**
     * Record or correct supplier/invoice details before settlement.
     */
    public function updateMurabahaProcurement(Request $request, int $id): JsonResponse
    {
        $contract = FinancingContract::findOrFail($id);
        Gate::authorize('view', $contract);

        $validated = $request->validate([
            'supplier_name' => ['sometimes', 'string', 'max:200'],
            'supplier_contact' => ['nullable', 'string', 'max:120'],
            'supplier_invoice_ref' => ['nullable', 'string', 'max:120'],
            'quotation_ref' => ['nullable', 'string', 'max:120'],
            'asset_description' => ['nullable', 'string', 'max:1000'],
        ]);

        $procurement = MurabahaProcurement::where('financing_contract_id', $contract->id)->firstOrFail();
        abort_unless($procurement->status === 'pending', 409, 'Supplier details cannot change after settlement.');

        $procurement->update(array_filter($validated, fn ($value) => $value !== null));

        return response()->json(['success' => true, 'data' => $procurement]);
    }

    /**
     * Verify institution ownership and possession — the Sharia gate before resale.
     */
    public function verifyMurabahaOwnership(Request $request, int $id): JsonResponse
    {
        $contract = FinancingContract::findOrFail($id);
        Gate::authorize('view', $contract);

        $procurement = MurabahaProcurement::where('financing_contract_id', $contract->id)->firstOrFail();

        try {
            $procurement = app(MurabahaLifecycleService::class)->verifyOwnership($procurement, $request->user());
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'message' => 'Ownership and possession verified.', 'data' => $procurement]);
    }

    /**
     * Execute the murabaha sale: freeze the price into a receivable and post
     * the sale accounting events. Blocked until ownership is verified.
     */
    public function executeMurabahaSale(Request $request, int $id): JsonResponse
    {
        $contract = FinancingContract::findOrFail($id);
        Gate::authorize('view', $contract);
        abort_unless($contract->product === 'murabaha', 422, 'Sale execution only applies to murabaha contracts.');

        try {
            $contract = app(MurabahaLifecycleService::class)->executeSale($contract, $request->user());
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'message' => 'Murabaha sale executed.', 'data' => $contract]);
    }
}
