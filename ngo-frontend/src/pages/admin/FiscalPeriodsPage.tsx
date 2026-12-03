import React, { useCallback, useEffect, useState } from "react";
import { api } from "@/lib/api";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { EmptyState, Skeleton } from "@/components/ui/empty-state";
import { ErrorState } from "@/components/ui/error-state";
import { toast } from "@/components/ui/toast-system";
import { Calendar, ClockAlert } from "@/lib/icons";

interface Period {
  id: number;
  name: string;
  start_date: string;
  end_date: string;
  status: string;
  closed_at?: string;
}

const statusClass = (status: string) => ({
  open: "bg-emerald-100 text-emerald-900",
  closed: "bg-amber-100 text-amber-900",
  locked: "bg-slate-200 text-slate-700",
}[status] || "bg-slate-100 text-slate-700");

export const FiscalPeriodsPage: React.FC = () => {
  const [periods, setPeriods] = useState<Period[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [action, setAction] = useState<{ kind: "close" | "reopen" | "lock"; period: Period } | null>(null);
  const [reason, setReason] = useState("");
  const [blockers, setBlockers] = useState<string[]>([]);
  const [busy, setBusy] = useState(false);

  const refresh = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const result = await api.gl.periods();
      setPeriods(result.data || []);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Fiscal periods unavailable.");
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => { void refresh(); }, [refresh]);

  const openClose = async (period: Period) => {
    setReason("");
    setBlockers([]);
    setAction({ kind: "close", period });
    try {
      const result = await api.gl.closeReadiness(period.id);
      setBlockers(result.data?.blockers || []);
    } catch {
      setBlockers(["Close-readiness check unavailable."]);
    }
  };

  const runAction = async () => {
    if (!action) return;
    setBusy(true);
    try {
      const id = action.period.id;
      if (action.kind === "close") await api.gl.closePeriod(id);
      if (action.kind === "lock") await api.gl.lockPeriod(id);
      if (action.kind === "reopen") await api.gl.reopenPeriod(id, reason);
      toast.success("Period updated.");
      setAction(null);
      setReason("");
      await refresh();
    } catch (reason_) {
      toast.error(reason_ instanceof Error ? reason_.message : "Action failed.");
    } finally {
      setBusy(false);
    }
  };

  if (error && !periods.length) {
    return <div className="p-5 sm:p-6"><ErrorState title="Fiscal periods unavailable" message={error} errorCode="PERIODS_UNAVAILABLE" onRetry={() => void refresh()} showFallbackToDemo={false} /></div>;
  }

  return (
    <div className="space-y-5 p-4 sm:p-6">
      <header>
        <h1 className="text-2xl font-extrabold text-slate-900 dark:text-white">Fiscal Periods</h1>
        <p className="mt-1 max-w-2xl text-sm leading-6 text-slate-600 dark:text-slate-300">Closing blocks new postings to the period; locking is final. Reopening requires a recorded reason and appropriate permissions.</p>
      </header>

      <Card className="rounded-2xl">
        <CardHeader><CardTitle className="flex items-center gap-2 text-base"><Calendar className="h-4 w-4 text-[#6D6E75]" /> Periods</CardTitle></CardHeader>
        <CardContent>
          {loading && !periods.length ? <div className="space-y-2">{[0, 1, 2].map((k) => <Skeleton key={k} className="h-12 rounded-lg" />)}</div> : periods.length ? <div className="overflow-x-auto">
            <table className="w-full text-left">
              <thead><tr className="border-b border-slate-200 text-xs text-slate-500 dark:border-slate-700">
                <th className="py-2 pl-2 font-medium">Period</th><th className="py-2 font-medium">Start</th><th className="py-2 font-medium">End</th><th className="py-2 font-medium">Status</th><th className="py-2 font-medium">Closed at</th><th className="py-2 font-medium" />
              </tr></thead>
              <tbody>
                {periods.map((period) => <tr key={period.id} className="border-b border-slate-100 dark:border-slate-800">
                  <td className="py-2 pl-2 text-sm font-medium">{period.name}</td>
                  <td className="py-2 text-xs">{new Date(period.start_date).toLocaleDateString()}</td>
                  <td className="py-2 text-xs">{new Date(period.end_date).toLocaleDateString()}</td>
                  <td className="py-2"><Badge className={`capitalize ${statusClass(period.status)}`}>{period.status}</Badge></td>
                  <td className="py-2 text-xs">{period.closed_at ? new Date(period.closed_at).toLocaleDateString() : "—"}</td>
                  <td className="py-2 pr-2"><div className="flex justify-end gap-2">
                    {period.status === "open" && <Button size="sm" variant="outline" onClick={() => void openClose(period)}>Close</Button>}
                    {period.status === "closed" && <>
                      <Button size="sm" variant="outline" onClick={() => { setReason(""); setAction({ kind: "reopen", period }); }}>Reopen</Button>
                      <Button size="sm" variant="outline" onClick={() => setAction({ kind: "lock", period })}>Lock</Button>
                    </>}
                  </div></td>
                </tr>)}
              </tbody>
            </table>
          </div> : <EmptyState title="No fiscal periods" description="No accounting periods exist for this organization." variant="general" />}
        </CardContent>
      </Card>

      <Dialog open={!!action} onOpenChange={(open) => { if (!open) setAction(null); }}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{action?.kind === "close" ? `Close ${action.period.name}` : action?.kind === "lock" ? `Lock ${action?.period.name}` : `Reopen ${action?.period.name}`}</DialogTitle>
            <DialogDescription>
              {action?.kind === "close" && "Closing prevents new journal postings to this period. Blockers must be resolved first."}
              {action?.kind === "lock" && "Locking is the final state — a locked period cannot be reopened."}
              {action?.kind === "reopen" && "Reopening is exceptional and audited. A reason is required."}
            </DialogDescription>
          </DialogHeader>
          {action?.kind === "close" && (blockers.length ? (
            <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2">
              <p className="flex items-center gap-2 text-xs font-semibold text-amber-900"><ClockAlert className="h-4 w-4" /> Close blockers</p>
              <ul className="mt-1 list-inside list-disc text-xs text-amber-900">{blockers.map((b, i) => <li key={i}>{b}</li>)}</ul>
            </div>
          ) : <p className="text-xs text-emerald-700">Close-readiness check passed — no blockers.</p>)}
          {action?.kind === "reopen" && (
            <label className="text-xs font-medium text-slate-600">Reason (required)
              <textarea rows={3} value={reason} onChange={(e) => setReason(e.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900" />
            </label>
          )}
          <DialogFooter>
            <Button variant="outline" onClick={() => setAction(null)}>Cancel</Button>
            <Button
              disabled={busy || (action?.kind === "reopen" && !reason.trim()) || (action?.kind === "close" && blockers.length > 0)}
              onClick={() => void runAction()}
            >Confirm</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
};
