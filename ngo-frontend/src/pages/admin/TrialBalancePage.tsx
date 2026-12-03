import React, { useCallback, useEffect, useState } from "react";
import { api } from "@/lib/api";
import { useAuthStore } from "@/store";
import { useBranchStore } from "@/store";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { EmptyState, Skeleton } from "@/components/ui/empty-state";
import { ErrorState } from "@/components/ui/error-state";
import { Scale } from "@/lib/icons";

interface TrialBalanceRow { code: string; name: string; type: string; debit: string; credit: string }

const money = (value: string) => Number(value).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });

export const TrialBalancePage: React.FC = () => {
  const user = useAuthStore((state) => state.user);
  const branches = useBranchStore((state) => state.branches);
  const [asOf, setAsOf] = useState(new Date().toISOString().slice(0, 10));
  const [branchId, setBranchId] = useState("");
  const [rows, setRows] = useState<TrialBalanceRow[]>([]);
  const [totals, setTotals] = useState<{ debit: string; credit: string }>({ debit: "0", credit: "0" });
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const refresh = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const result = await api.gl.trialBalance({ as_of: asOf, branch_id: branchId || undefined });
      setRows(result.data?.accounts || []);
      setTotals(result.data?.totals || { debit: "0", credit: "0" });
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Trial balance unavailable.");
    } finally {
      setLoading(false);
    }
  }, [asOf, branchId]);

  useEffect(() => { void refresh(); }, [refresh]);

  const balanced = Number(totals.debit) === Number(totals.credit);

  if (error && !rows.length) {
    return <div className="p-5 sm:p-6"><ErrorState title="Trial balance unavailable" message={error} errorCode="TRIAL_BALANCE_UNAVAILABLE" onRetry={() => void refresh()} showFallbackToDemo={false} /></div>;
  }

  return (
    <div className="space-y-5 p-4 sm:p-6">
      <header className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-extrabold text-slate-900 dark:text-white">Trial Balance</h1>
          <p className="mt-1 max-w-2xl text-sm leading-6 text-slate-600 dark:text-slate-300">Net posted balances per account as of the selected date. Debits must equal credits — any imbalance indicates a posting integrity failure.</p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <input aria-label="As of date" type="date" value={asOf} onChange={(e) => setAsOf(e.target.value)} className="h-9 rounded-lg border border-slate-200 bg-white px-2 text-sm dark:border-slate-700 dark:bg-slate-900" />
          {user?.role === "admin" && <select aria-label="Filter by branch" value={branchId} onChange={(e) => setBranchId(e.target.value)} className="h-9 rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900"><option value="">All branches</option>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</select>}
        </div>
      </header>

      <Card className="rounded-2xl">
        <CardHeader>
          <div className="flex flex-wrap items-center justify-between gap-2">
            <CardTitle className="flex items-center gap-2 text-base"><Scale className="h-4 w-4 text-[#6D6E75]" /> As of {new Date(asOf).toLocaleDateString()}</CardTitle>
            <Badge className={balanced ? "bg-emerald-100 text-emerald-900" : "bg-rose-100 text-rose-900"}>{balanced ? "Balanced" : "Out of balance"}</Badge>
          </div>
        </CardHeader>
        <CardContent>
          {loading && !rows.length ? <div className="space-y-2">{[0, 1, 2].map((k) => <Skeleton key={k} className="h-10 rounded-lg" />)}</div> : rows.length ? <div className="overflow-x-auto">
            <table className="w-full text-left">
              <thead><tr className="border-b border-slate-200 text-xs text-slate-500 dark:border-slate-700">
                <th className="py-2 pl-2 font-medium">Code</th><th className="py-2 font-medium">Account</th><th className="py-2 font-medium">Type</th><th className="py-2 text-right font-medium">Debit</th><th className="py-2 pr-2 text-right font-medium">Credit</th>
              </tr></thead>
              <tbody>
                {rows.map((row) => <tr key={row.code} className="border-b border-slate-100 dark:border-slate-800">
                  <td className="py-1.5 pl-2 font-mono text-xs">{row.code}</td>
                  <td className="py-1.5 text-sm">{row.name}</td>
                  <td className="py-1.5 text-xs capitalize text-slate-500">{row.type}</td>
                  <td className="py-1.5 text-right font-mono text-sm">{money(row.debit)}</td>
                  <td className="py-1.5 pr-2 text-right font-mono text-sm">{money(row.credit)}</td>
                </tr>)}
                <tr className="font-semibold">
                  <td className="py-2 pl-2" colSpan={3}>Totals</td>
                  <td className="py-2 text-right font-mono">{money(totals.debit)}</td>
                  <td className="py-2 pr-2 text-right font-mono">{money(totals.credit)}</td>
                </tr>
              </tbody>
            </table>
          </div> : <EmptyState title="No posted balances" description="No posted journal lines exist up to this date." variant="general" />}
        </CardContent>
      </Card>
    </div>
  );
};
