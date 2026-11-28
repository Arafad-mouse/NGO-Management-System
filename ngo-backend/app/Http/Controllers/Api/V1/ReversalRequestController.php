<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Collection;
use App\Models\JournalEntry;
use App\Models\ReversalRequest;
use App\Services\AuditLogger;
use App\Services\PostingService;
use App\Services\ReverseCollectionService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Maker-checker queue for financial reversals. Any staff+ may request;
 * admin/manager review, and the reviewer can never be the requester.
 */
class ReversalRequestController extends Controller
{
    public static function createRequest(string $targetType, int $targetId, string $reason, $user): ReversalRequest
    {
        if (ReversalRequest::where('target_type', $targetType)->where('target_id', $targetId)->where('status', 'pending')->exists()) {
            throw new InvalidArgumentException('A reversal request is already pending for this record.');
        }

        $req = ReversalRequest::create([
            'target_type'  => $targetType,
            'target_id'    => $targetId,
            'reason'       => $reason,
            'status'       => 'pending',
            'requested_by' => $user->id,
        ]);

        AuditLogger::record($user, 'reversal.requested', $req, null, [
            'target_type' => $targetType,
            'target_id'   => $targetId,
            'reason'      => $reason,
        ]);

        return $req;
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = ReversalRequest::with(['requester:id,name,branch_id', 'reviewer:id,name']);

        if (in_array($user->role, ['manager', 'staff'], true)) {
            $query->whereHas('requester', fn($q) => $q->where('branch_id', $user->branch_id));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        return response()->json([
            'success' => true,
            'data'    => $query->orderByDesc('id')->paginate($request->query('per_page', 50))->items(),
        ]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $req = ReversalRequest::findOrFail($id);
        $user = $request->user();

        if ($req->requested_by === $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Maker-checker: the reviewer cannot be the requester.',
                'code'    => 'MAKER_EQUALS_CHECKER',
            ], 403);
        }

        try {
            DB::transaction(function () use ($req, $user) {
                $locked = ReversalRequest::where('id', $req->id)->lockForUpdate()->firstOrFail();
                if ($locked->status !== 'pending') {
                    throw new InvalidArgumentException("Reversal request is {$locked->status}.");
                }

                if ($locked->target_type === 'collection') {
                    ReverseCollectionService::execute($locked->target_id, $user, $locked->reason);
                } elseif ($locked->target_type === 'journal_entry') {
                    $je = JournalEntry::lockForUpdate()->findOrFail($locked->target_id);
                    PostingService::reverse($je, $user, $locked->reason);
                } else {
                    throw new InvalidArgumentException("Unknown reversal target '{$locked->target_type}'.");
                }

                $locked->status = 'approved';
                $locked->reviewed_by = $user->id;
                $locked->reviewed_at = Carbon::now('Asia/Dhaka');
                $locked->save();

                AuditLogger::record($user, 'reversal.approved', $locked, ['status' => 'pending'], ['status' => 'approved']);
            });
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'message' => 'Reversal executed.']);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $req = ReversalRequest::findOrFail($id);
        $user = $request->user();

        if ($req->requested_by === $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Maker-checker: the reviewer cannot be the requester.',
                'code'    => 'MAKER_EQUALS_CHECKER',
            ], 403);
        }
        if ($req->status !== 'pending') {
            return response()->json(['success' => false, 'message' => "Reversal request is {$req->status}."], 422);
        }

        $req->status = 'rejected';
        $req->reviewed_by = $user->id;
        $req->reviewed_at = Carbon::now('Asia/Dhaka');
        $req->save();

        AuditLogger::record($user, 'reversal.rejected', $req, ['status' => 'pending'], ['status' => 'rejected']);

        return response()->json(['success' => true, 'message' => 'Reversal request rejected.']);
    }
}
