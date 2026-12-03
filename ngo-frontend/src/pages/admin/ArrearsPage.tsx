import React, { useCallback, useEffect, useState } from "react";
import { api } from "@/lib/api";
import { useBranchStore } from "@/store";
import { formatCurrency, formatDate } from "@/lib/utils";
import { toast } from "@/components/ui/toast-system";
import { Card, CardHeader, CardTitle } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Badge } from "@/components/ui/badge";
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import {
  Search,
  AlertTriangle,
  ClockAlert,
  Users,
  FileText,
  Phone,
  MapPin,
  Notebook,
  Handshake,
} from "@/lib/icons";
import { TableSkeleton, CardSkeleton } from "@/components/ui/loading-state";
import { EmptyState } from "@/components/ui/empty-state";
import { ErrorBoundary } from "@/components/ui/error-state";

const BUCKETS = [
  { key: "1-30", label: "1–30 days", tone: "text-amber-600", bar: "bg-amber-400" },
  { key: "31-60", label: "31–60 days", tone: "text-orange-600", bar: "bg-orange-500" },
  { key: "61-90", label: "61–90 days", tone: "text-rose-600", bar: "bg-rose-500" },
  { key: "90+", label: "90+ days", tone: "text-red-700", bar: "bg-red-600" },
];

const BUCKET_VARIANT: Record<string, "warning" | "destructive" | "outline" | "secondary"> = {
  "1-30": "warning",
  "31-60": "warning",
  "61-90": "destructive",
  "90+": "destructive",
};

const ACTIVITY_TYPES = [
  { value: "call", label: "Phone call", icon: Phone },
  { value: "visit", label: "Field visit", icon: MapPin },
  { value: "note", label: "Note", icon: Notebook },
  { value: "promise_to_pay", label: "Promise to pay", icon: Handshake },
];

export const ArrearsPage: React.FC = () => {
  const { branches } = useBranchStore();
  const [items, setItems] = useState<any[]>([]);
  const [summary, setSummary] = useState<any>(null);
  const [meta, setMeta] = useState({ currentPage: 1, lastPage: 1, total: 0 });
  const [search, setSearch] = useState("");
  const [bucketFilter, setBucketFilter] = useState("all");
  const [branchFilter, setBranchFilter] = useState("all");
  const [page, setPage] = useState(1);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState("");

  const [activityFor, setActivityFor] = useState<any | null>(null);
  const [activities, setActivities] = useState<any[]>([]);
  const [activityForm, setActivityForm] = useState<Record<string, string>>({ type: "call" });
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    setIsLoading(true);
    setError("");
    try {
      const params: Record<string, string | number> = { page, per_page: 20 };
      if (search) params.search = search;
      if (bucketFilter !== "all") params.bucket = bucketFilter;
      if (branchFilter !== "all") params.branch_id = branchFilter;
      const [listRes, sumRes] = await Promise.all([
        api.arrears.list(params),
        api.arrears.summary(branchFilter === "all" ? null : branchFilter),
      ]);
      setItems(listRes.data || []);
      setMeta({ currentPage: listRes.meta?.currentPage ?? 1, lastPage: listRes.meta?.lastPage ?? 1, total: listRes.meta?.total ?? 0 });
      setSummary(sumRes.data || null);
    } catch (e: any) {
      setError(e?.message || "Could not load arrears.");
    } finally {
      setIsLoading(false);
    }
  }, [search, bucketFilter, branchFilter, page]);

  useEffect(() => {
    const t = setTimeout(load, 300);
    return () => clearTimeout(t);
  }, [load]);

  const openActivities = async (row: any) => {
    setActivityFor(row);
    setActivityForm({ type: "call" });
    try {
      const res = await api.arrears.activities(row.loanId);
      setActivities(res.data || []);
    } catch {
      setActivities([]);
    }
  };

  const submitActivity = async () => {
    if (!activityFor) return;
    setBusy(true);
    try {
      await api.arrears.addActivity(activityFor.loanId, {
        type: activityForm.type,
        notes: activityForm.notes || undefined,
        loan_installment_id: activityFor.installmentId,
        promised_amount: activityForm.promised_amount ? Number(activityForm.promised_amount) : undefined,
        promised_date: activityForm.promised_date || undefined,
        follow_up_at: activityForm.follow_up_at || undefined,
        status: "open",
      });
      toast.success("Recovery activity recorded.");
      const res = await api.arrears.activities(activityFor.loanId);
      setActivities(res.data || []);
      setActivityForm({ type: "call" });
    } catch (e: any) {
      toast.error(e?.message || "Could not save activity.");
    } finally {
      setBusy(false);
    }
  };

  const kpis = [
    { label: "Total Overdue", value: formatCurrency(Number(summary?.totalOverdueAmount || 0)), icon: AlertTriangle, tone: "text-rose-600" },
    { label: "Overdue Contracts", value: summary?.overdueContracts ?? 0, icon: FileText, tone: "text-orange-600" },
    { label: "Customers Overdue", value: summary?.overdueCustomers ?? 0, icon: Users, tone: "text-amber-600" },
    { label: "Overdue Installments", value: summary?.overdueInstallments ?? 0, icon: ClockAlert, tone: "text-red-600" },
  ];

  if (isLoading && items.length === 0) {
    return (
      <div className="space-y-6 pb-12">
        <div className="h-8 w-64 animate-pulse rounded-xl bg-slate-200 dark:bg-slate-800" />
        <CardSkeleton count={3} />
        <TableSkeleton rows={5} cols={9} />
      </div>
    );
  }

  return (
    <ErrorBoundary fallbackTitle="Arrears Error">
      <div className="space-y-6 animate-fade-in pb-12">
        <div>
          <h1 className="text-2xl sm:text-3xl font-extrabold tracking-tight text-slate-900 dark:text-white">
            Arrears & Overdue
          </h1>
          <p className="text-xs sm:text-sm text-slate-500 dark:text-slate-400 mt-1">
            Overdue installment monitoring, aging analysis and recovery management.
          </p>
        </div>

        {error && <div className="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300">{error}</div>}

        <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
          {kpis.map((k) => (
            <div key={k.label} className="rounded-2xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900">
              <k.icon className={`h-5 w-5 ${k.tone}`} />
              <div className="mt-2 text-xl font-extrabold text-slate-900 dark:text-white financial-value">{k.value}</div>
              <div className="text-[10px] font-semibold uppercase tracking-wider text-slate-400">{k.label}</div>
            </div>
          ))}
        </div>

        {/* Aging buckets */}
        <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
          {BUCKETS.map((b) => {
            const data = summary?.aging?.[b.key];
            return (
              <button
                key={b.key}
                onClick={() => { setBucketFilter(bucketFilter === b.key ? "all" : b.key); setPage(1); }}
                className={`rounded-2xl border p-4 text-left transition-all ${bucketFilter === b.key ? "border-brand-400 ring-2 ring-brand-200 dark:ring-brand-900" : "border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900"}`}
              >
                <div className={`h-1.5 w-full rounded-full ${b.bar} mb-3`} />
                <div className={`text-lg font-extrabold ${b.tone}`}>{formatCurrency(Number(data?.amount || 0))}</div>
                <div className="text-[11px] font-semibold text-slate-500">{b.label} · {data?.count ?? 0} installments</div>
              </button>
            );
          })}
        </div>

        <Card className="rounded-2xl p-4">
          <div className="grid grid-cols-1 sm:grid-cols-4 gap-3">
            <div className="sm:col-span-2">
              <Input
                placeholder="Search customer, loan or contract…"
                value={search}
                onChange={(e) => { setSearch(e.target.value); setPage(1); }}
                leftIcon={<Search className="h-4 w-4" />}
              />
            </div>
            <select
              value={branchFilter}
              onChange={(e) => { setBranchFilter(e.target.value); setPage(1); }}
              className="flex h-10 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-medium dark:border-slate-800 dark:bg-slate-900"
            >
              <option value="all">All Branches</option>
              {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </select>
            <Button variant="outline" onClick={() => { setBucketFilter("all"); setSearch(""); setPage(1); }}>Reset</Button>
          </div>
        </Card>

        <Card className="rounded-2xl overflow-hidden">
          <CardHeader className="pb-3 border-b border-slate-100 dark:border-slate-800">
            <CardTitle className="text-sm font-bold">Overdue Installments ({meta.total})</CardTitle>
          </CardHeader>
          <div className="overflow-x-auto">
            <table className="w-full text-xs">
              <thead>
                <tr className="border-b border-slate-200 dark:border-slate-800 text-slate-400 text-[11px] uppercase tracking-wider text-left bg-slate-50/50 dark:bg-slate-900/50">
                  <th className="py-3 px-4 font-medium">Customer</th>
                  <th className="py-3 px-4 font-medium">Contract / Loan</th>
                  <th className="py-3 px-4 font-medium">Due Date</th>
                  <th className="py-3 px-4 font-medium text-center">Days Overdue</th>
                  <th className="py-3 px-4 font-medium">Aging</th>
                  <th className="py-3 px-4 font-medium text-right">Outstanding</th>
                  <th className="py-3 px-4 font-medium">Branch</th>
                  <th className="py-3 px-4 font-medium">Officer</th>
                  <th className="py-3 px-4 font-medium text-right">Recovery</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                {items.length === 0 ? (
                  <tr>
                    <td colSpan={9} className="py-2">
                      <EmptyState
                        variant="general"
                        title="No Overdue Installments"
                        description="Overdue obligations will appear here with aging analysis."
                        className="border-none bg-transparent shadow-none"
                      />
                    </td>
                  </tr>
                ) : items.map((i) => (
                  <tr key={i.installmentId} className="hover:bg-slate-50/80 dark:hover:bg-slate-800/40">
                    <td className="py-3 px-4">
                      <div className="font-bold text-slate-900 dark:text-white">{i.customerName}</div>
                      <div className="text-[10px] text-slate-400 font-mono">{i.customerCode} · {i.phone}</div>
                    </td>
                    <td className="py-3 px-4">
                      <div className="font-mono font-medium text-slate-700 dark:text-slate-300">{i.loanNumber}</div>
                      {i.contractReference && <div className="text-[10px] text-slate-400 font-mono">{i.contractReference}</div>}
                    </td>
                    <td className="py-3 px-4 text-slate-600 dark:text-slate-300">{i.dueDate ? formatDate(i.dueDate) : "—"}</td>
                    <td className="py-3 px-4 text-center font-bold text-rose-600">{i.daysOverdue}</td>
                    <td className="py-3 px-4"><Badge variant={BUCKET_VARIANT[i.agingBucket] || "outline"}>{i.agingBucket}d</Badge></td>
                    <td className="py-3 px-4 text-right font-bold financial-value text-slate-800 dark:text-slate-200">{formatCurrency(Number(i.outstandingAmount))}</td>
                    <td className="py-3 px-4 text-slate-500">{i.branchName}</td>
                    <td className="py-3 px-4 text-slate-500">{i.assignedOfficerName || "—"}</td>
                    <td className="py-3 px-4 text-right">
                      <Button size="sm" variant="outline" className="h-7 text-[11px]" onClick={() => openActivities(i)}>
                        Log activity
                      </Button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {meta.lastPage > 1 && (
            <div className="flex items-center justify-between border-t border-slate-100 px-4 py-3 dark:border-slate-800">
              <span className="text-xs text-slate-400">Page {meta.currentPage} of {meta.lastPage}</span>
              <div className="flex gap-2">
                <Button size="sm" variant="outline" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>Prev</Button>
                <Button size="sm" variant="outline" disabled={page >= meta.lastPage} onClick={() => setPage((p) => p + 1)}>Next</Button>
              </div>
            </div>
          )}
        </Card>

        {/* Recovery Activity Dialog */}
        <Dialog open={!!activityFor} onOpenChange={(o) => !o && setActivityFor(null)}>
          <DialogContent className="max-w-lg">
            <DialogHeader>
              <DialogTitle>
                Recovery — {activityFor?.customerName} · {activityFor?.loanNumber}
              </DialogTitle>
            </DialogHeader>
            {activityFor && (
              <div className="space-y-3">
                <div className="grid grid-cols-3 gap-2 text-xs">
                  <div className="rounded-lg bg-slate-50 p-2 dark:bg-slate-900/60"><div className="text-slate-400">Outstanding</div><div className="font-bold">{formatCurrency(Number(activityFor.outstandingAmount))}</div></div>
                  <div className="rounded-lg bg-slate-50 p-2 dark:bg-slate-900/60"><div className="text-slate-400">Days overdue</div><div className="font-bold text-rose-600">{activityFor.daysOverdue}</div></div>
                  <div className="rounded-lg bg-slate-50 p-2 dark:bg-slate-900/60"><div className="text-slate-400">Installment</div><div className="font-bold">#{activityFor.installmentNo}</div></div>
                </div>

                <div className="flex flex-wrap gap-2">
                  {ACTIVITY_TYPES.map((t) => (
                    <button
                      key={t.value}
                      onClick={() => setActivityForm((f) => ({ ...f, type: t.value }))}
                      className={`flex items-center gap-1.5 rounded-lg border px-3 py-1.5 text-xs font-semibold ${activityForm.type === t.value ? "border-brand-500 bg-brand-50 text-brand-800 dark:bg-brand-950/40 dark:text-brand-300" : "border-slate-200 text-slate-600 dark:border-slate-700 dark:text-slate-300"}`}
                    >
                      <t.icon className="h-3.5 w-3.5" /> {t.label}
                    </button>
                  ))}
                </div>

                <textarea
                  rows={2}
                  placeholder="Notes…"
                  value={activityForm.notes || ""}
                  onChange={(e) => setActivityForm((f) => ({ ...f, notes: e.target.value }))}
                  className="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm dark:border-slate-800 dark:bg-slate-900"
                />

                {activityForm.type === "promise_to_pay" && (
                  <div className="grid grid-cols-3 gap-2">
                    <div>
                      <label className="text-[10px] font-semibold text-slate-400">Promised amount</label>
                      <Input type="number" value={activityForm.promised_amount || ""} onChange={(e) => setActivityForm((f) => ({ ...f, promised_amount: e.target.value }))} />
                    </div>
                    <div>
                      <label className="text-[10px] font-semibold text-slate-400">Promised date</label>
                      <Input type="date" value={activityForm.promised_date || ""} onChange={(e) => setActivityForm((f) => ({ ...f, promised_date: e.target.value }))} />
                    </div>
                    <div>
                      <label className="text-[10px] font-semibold text-slate-400">Follow-up date</label>
                      <Input type="date" value={activityForm.follow_up_at || ""} onChange={(e) => setActivityForm((f) => ({ ...f, follow_up_at: e.target.value }))} />
                    </div>
                  </div>
                )}

                <Button className="w-full" onClick={submitActivity} disabled={busy}>
                  {busy ? "Saving…" : "Save Activity"}
                </Button>

                <div className="max-h-48 space-y-2 overflow-y-auto">
                  {activities.length === 0 && <p className="text-xs text-slate-400">No recovery activities yet.</p>}
                  {activities.map((a) => (
                    <div key={a.id} className="rounded-lg border border-slate-100 p-2 text-xs dark:border-slate-800">
                      <div className="flex items-center justify-between">
                        <Badge variant="outline" className="capitalize">{a.type.replaceAll("_", " ")}</Badge>
                        <span className="text-[10px] text-slate-400">{a.created_at ? formatDate(a.created_at) : ""}</span>
                      </div>
                      {a.notes && <p className="mt-1 text-slate-600 dark:text-slate-300">{a.notes}</p>}
                      {a.promised_amount && <p className="mt-0.5 text-[10px] text-slate-400">PTP: {formatCurrency(Number(a.promised_amount))} by {a.promised_date ? formatDate(a.promised_date) : "—"}</p>}
                    </div>
                  ))}
                </div>
              </div>
            )}
          </DialogContent>
        </Dialog>
      </div>
    </ErrorBoundary>
  );
};

export default ArrearsPage;
