<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Services\AuditLogger;
use App\Services\PostingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class GlController extends Controller
{
    public function accounts(): JsonResponse
    {
        $accounts = GlAccount::with('children')->whereNull('parent_id')->orderBy('code')->get();

        $map = fn(GlAccount $a) => [
            'id'         => $a->id,
            'code'       => $a->code,
            'name'       => $a->name,
            'type'       => $a->type,
            'currency'   => $a->currency,
            'isPostable' => $a->is_postable,
            'isActive'   => $a->is_active,
            'children'   => $a->children->map($map)->values(),
        ];

        return response()->json([
            'success' => true,
            'data'    => $accounts->map($map)->values(),
        ]);
    }

    public function storeAccount(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code'        => [
                'required', 'string', 'max:20',
                Rule::unique('chart_of_accounts', 'code')->where('organization_id', app(\App\Support\OrganizationContext::class)->id()),
            ],
            'name'        => 'required|string|max:120',
            'type'        => 'required|in:asset,liability,equity,income,expense',
            'parent_id'   => [
                'nullable',
                Rule::exists('chart_of_accounts', 'id')->where('organization_id', app(\App\Support\OrganizationContext::class)->id()),
            ],
            'currency'    => 'nullable|string|max:5',
            'is_postable' => 'boolean',
        ]);

        $account = GlAccount::create($validated);
        AuditLogger::record($request->user(), 'gl.account.created', $account, null, $account->toArray());

        return response()->json(['success' => true, 'data' => $account], 201);
    }

    public function journals(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = JournalEntry::with(['lines.account'])->whereIn('status', ['posted', 'reversed']);

        if (in_array($user->role, ['manager', 'staff'], true)) {
            $query->where('branch_id', $user->branch_id);
        } elseif ($request->filled('branch_id')) {
            $query->where('branch_id', $request->query('branch_id'));
        }
        if ($request->filled('event')) {
            $query->where('event', $request->query('event'));
        }
        if ($request->filled('from')) {
            $query->whereDate('entry_date', '>=', $request->query('from'));
        }
        if ($request->filled('to')) {
            $query->whereDate('entry_date', '<=', $request->query('to'));
        }

        $journals = $query->orderByDesc('id')->paginate($request->query('per_page', 50));

        return response()->json([
            'success' => true,
            'data'    => $journals->items(),
            'meta'    => [
                'currentPage' => $journals->currentPage(),
                'lastPage'    => $journals->lastPage(),
                'total'       => $journals->total(),
            ],
        ]);
    }

    public function journal(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $query = JournalEntry::with(['lines.account', 'reversals', 'reversalOf']);
        if (in_array($user->role, ['manager', 'staff'], true)) {
            $query->where('branch_id', $user->branch_id);
        }
        $je = $query->findOrFail($id);

        return response()->json(['success' => true, 'data' => $je]);
    }

    public function storeJournal(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'lines'              => 'required|array|min:2',
            'lines.*.account_id' => 'required|exists:chart_of_accounts,id',
            'lines.*.debit'      => 'required|numeric|min:0',
            'lines.*.credit'     => 'required|numeric|min:0',
            'memo'               => 'nullable|string|max:500',
            'entry_date'         => 'nullable|date',
            'branch_id'          => 'nullable|exists:branches,id',
            'currency'           => 'nullable|string|max:5',
        ]);

        $je = DB::transaction(function () use ($validated, $request) {
            return PostingService::postManual($validated['lines'], [
                'memo'       => $validated['memo'] ?? null,
                'entry_date' => $validated['entry_date'] ?? null,
                'branch_id'  => $validated['branch_id'] ?? null,
                'currency'   => $validated['currency'] ?? null,
                'actor'      => $request->user(),
            ]);
        });

        AuditLogger::record($request->user(), 'gl.journal.posted', $je, null, [
            'journal_number' => $je->journal_number,
        ]);

        return response()->json([
            'success' => true,
            'data'    => $je->load('lines.account'),
        ], 201);
    }

    /**
     * Creates a reversal request for this journal — executed by a reviewer
     * (maker-checker via /reversal-requests/{id}/approve).
     */
    public function reverseJournal(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['reason' => 'required|string|max:500']);

        $je = JournalEntry::findOrFail($id);
        $req = ReversalRequestController::createRequest('journal_entry', $je->id, $validated['reason'], $request->user());

        return response()->json([
            'success' => true,
            'message' => 'Reversal request created; pending approval.',
            'data'    => $req,
        ], 201);
    }
}
