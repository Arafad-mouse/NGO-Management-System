import React, { useCallback, useEffect, useState } from "react";
import { api } from "@/lib/api";
import { useAuthStore, useBranchStore } from "@/store";
import { formatCurrency, formatDate } from "@/lib/utils";
import { toast } from "@/components/ui/toast-system";
import { Card, CardHeader, CardTitle, CardContent } from "@/components/ui/card";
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
  Plus,
  CheckCircle2,
  Clock,
  Banknote,
  Building,
  HandCoins,
  X,
} from "@/lib/icons";
import { TableSkeleton, CardSkeleton } from "@/components/ui/loading-state";
import { EmptyState } from "@/components/ui/empty-state";
import { ErrorBoundary } from "@/components/ui/error-state";

const STATUS_VARIANT: Record<string, "default" | "secondary" | "destructive" | "outline" | "warning" | "success"> = {
  pending_verification: "warning",
  authorized: "secondary",
  processing: "secondary",
  completed: "success",
  failed: "destructive",
  cancelled: "outline",
};

const PRODUCT_LABELS: Record<string, string> = {
  murabaha: "Murabaha",
  ijara: "Ijara",
  musharaka: "Musharaka",
};

export const DisbursementsPage: React.FC = () => {
  const user = useAuthStore((s) => s.user);
  const { branches } = useBranchStore();
  const canApprove = ["admin", "manager"].includes(String(user?.role));

  const [items, setItems] = useState<any[]>([]);
  const [summary, setSummary] = useState<any>(null);
  const [meta, setMeta] = useState({ currentPage: 1, lastPage: 1, total: 0 });
  const [search, setSearch] = useState("");
  const [statusFilter, setStatusFilter] = useState("all");
  const [branchFilter, setBranchFilter] = useState("all");
  const [page, setPage] = useState(1);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState("");

  const [isCreateOpen, setIsCreateOpen] = useState(false);
  const [applications, setApplications] = useState<any[]>([]);
  const [form, setForm] = useState<Record<string, string>>({});
  const [busyId, setBusyId] = useState<number | null>(null);
  const [reasonFor, setReasonFor] = useState<{ id: number; action: "fail" | "cancel" } | null>(null);
  const [reason, setReason] = useState("");

  const load = useCallback(async () => {
    setIsLoading(true);
    setError("");
    try {
      const params: Record<string, string | number> = { page, per_page: 20 };
      if (search) params.search = search;
      if (statusFilter !== "all") params.status = statusFilter;
      if (branchFilter !== "all") params.branch_id = branchFilter;
      const [listRes, sumRes] = await Promise.all([
        api.disbursements.list(params),
        api.disbursements.summary(branchFilter === "all" ? null : branchFilter),
      ]);
      setItems(listRes.data || []);
      setMeta({ currentPage: listRes.meta?.currentPage ?? 1, lastPage: listRes.meta?.lastPage ?? 1, total: listRes.meta?.total ?? 0 });
      setSummary(sumRes.data || null);
    } catch (e: any) {
      setError(e?.message || "Could not load disbursements.");
    } finally {
      setIsLoading(false);
    }
  }, [search, statusFilter, branchFilter, page]);

  useEffect(() => {
    const t = setTimeout(load, 300);
    return () => clearTimeout(t);
  }, [load]);

  const openCreate = async () => {
    setIsCreateOpen(true);
    setForm({});
    try {
      const res = await api.financingApplications.list({ status: "approved", per_page: 100 });
      setApplications((res.data || []).filter((a: any) => !a.contract));
    } catch {
      setApplications([]);
    }
  };

  const principal = Number(form.principal_amount || 0);
  const profit = Number(form.profit_amount || 0);
  const computedTotal = principal + profit;

  const submitCreate = async () => {
    if (!form.financing_application_id) {
      toast.error("Select an approved financing application.");
      return;
    }
    setBusyId(-1);
    try {
      await api.disbursements.create({
        financing_application_id: Number(form.financing_application_id),
        principal_amount: principal,
        profit_amount: profit || 0,
        total_payable_amount: computedTotal,
        number_of_installments: form.number_of_installments ? Number(form.number_of_installments) : undefined,
        frequency: form.frequency || "weekly",
        start_date: form.start_date || undefined,
        payment_channel: form.payment_channel || "cash",
        payment_reference: form.payment_reference || undefined,
        idempotency_key: crypto.randomUUID(),
      });
      toast.success("Disbursement requested.");
      setIsCreateOpen(false);
      load();
    } catch (e: any) {
      toast.error(e?.message || "Could not create disbursement.");
    } finally {
      setBusyId(null);
    }
  };

  const act = async (id: number, action: "authorize" | "execute") => {
    setBusyId(id);
    try {
      if (action === "authorize") await api.disbursements.authorize(id);
      else await api.disbursements.execute(id);
      toast.success(action === "authorize" ? "Disbursement authorized." : "Disbursement completed.");
      load();
    } catch (e: any) {
      toast.error(e?.message || "Action failed.");
    } finally {
      setBusyId(null);
    }
  };

  const submitReason = async () => {
    if (!reasonFor || !reason.trim()) return;
    setBusyId(reasonFor.id);
    try {
      if (reasonFor.action === "fail") await api.disbursements.fail(reasonFor.id, reason.trim());
      else await api.disbursements.cancel(reasonFor.id, reason.trim());
      toast.success(reasonFor.action === "fail" ? "Marked as failed." : "Cancelled.");
      setReasonFor(null);
      setReason("");
      load();
    } catch (e: any) {
      toast.error(e?.message || "Action failed.");
    } finally {
      setBusyId(null);
    }
  };

  const kpis = [
    { label: "Pending Verification", value: summary?.pendingVerification ?? 0, icon: Clock, tone: "text-amber-600" },
    { label: "Authorized", value: summary?.authorized ?? 0, icon: CheckCircle2, tone: "text-blue-600" },
    { label: "Disbursed Today", value: summary?.disbursedToday ?? 0, icon: Banknote, tone: "text-emerald-600" },
    { label: "Disbursed This Month", value: summary?.disbursedThisMonth ?? 0, icon: HandCoins, tone: "text-emerald-600" },
    { label: "Failed / Cancelled", value: summary?.failedOrCancelled ?? 0, icon: X, tone: "text-rose-600" },
  ];

  if (isLoading && items.length === 0) {
    return (
      <div className="space-y-6 pb-12">
        <div className="h-8 w-64 animate-pulse rounded-xl bg-slate-200 dark:bg-slate-800" />
        <CardSkeleton count={3} />
        <TableSkeleton rows={5} cols={7} />
      </div>
    );
  }

  return (
    <ErrorBoundary fallbackTitle="Disbursements Error">
      <div className="space-y-6 animate-fade-in pb-12">
        <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
          <div>
            <h1 className="text-2xl sm:text-3xl font-extrabold tracking-tight text-slate-900 dark:text-white">
              Disbursements
            </h1>
            <p className="text-xs sm:text-sm text-slate-500 dark:text-slate-400 mt-1">
              Controlled release of approved Murabaha, Ijara and Musharaka financing.
            </p>
          </div>
          <Button onClick={openCreate} className="gap-2">
            <Plus className="h-4 w-4" /> New Disbursement
          </Button>
        </div>

        {error && <div className="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300">{error}</div>}

        <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4">
          {kpis.map((k) => (
            <div key={k.label} className="rounded-2xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900">
              <k.icon className={`h-5 w-5 ${k.tone}`} />
              <div className="mt-2 text-2xl font-extrabold text-slate-900 dark:text-white financial-value">{k.value}</div>
              <div className="text-[11px] font-semibold uppercase tracking-wider text-slate-400">{k.label}</div>
            </div>
          ))}
        </div>

        <Card className="rounded-2xl p-4">
          <div className="grid grid-cols-1 sm:grid-cols-4 gap-3">
            <div className="sm:col-span-2">
              <Input
                placeholder="Search by disbursement, contract, customer..."
                value={search}
                onChange={(e) => { setSearch(e.target.value); setPage(1); }}
                leftIcon={<Search className="h-4 w-4" />}
              />
            </div>
            <select
              value={statusFilter}
              onChange={(e) => { setStatusFilter(e.target.value); setPage(1); }}
              className="flex h-10 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-medium dark:border-slate-800 dark:bg-slate-900"
            >
              <option value="all">All Statuses</option>
              {Object.keys(STATUS_VARIANT).map((s) => <option key={s} value={s}>{s.replaceAll("_", " ")}</option>)}
            </select>
            <select
              value={branchFilter}
              onChange={(e) => { setBranchFilter(e.target.value); setPage(1); }}
              className="flex h-10 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-medium dark:border-slate-800 dark:bg-slate-900"
            >
              <option value="all">All Branches</option>
              {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </select>
          </div>
        </Card>

        <Card className="rounded-2xl overflow-hidden">
          <CardHeader className="pb-3 border-b border-slate-100 dark:border-slate-800">
            <CardTitle className="text-sm font-bold">
              Disbursement Queue ({meta.total})
            </CardTitle>
          </CardHeader>
          <div className="overflow-x-auto">
            <table className="w-full text-xs">
              <thead>
                <tr className="border-b border-slate-200 dark:border-slate-800 text-slate-400 text-[11px] uppercase tracking-wider text-left bg-slate-50/50 dark:bg-slate-900/50">
                  <th className="py-3 px-4 font-medium">Reference</th>
                  <th className="py-3 px-4 font-medium">Customer</th>
                  <th className="py-3 px-4 font-medium">Product</th>
                  <th className="py-3 px-4 font-medium">Branch</th>
                  <th className="py-3 px-4 font-medium text-right">Amount</th>
                  <th className="py-3 px-4 font-medium">Requested</th>
                  <th className="py-3 px-4 font-medium">Status</th>
                  <th className="py-3 px-4 font-medium text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                {items.length === 0 ? (
                  <tr>
                    <td colSpan={8} className="py-2">
                      <EmptyState
                        variant="general"
                        title="No Disbursements"
                        description="Approved financing applications will appear here for controlled disbursement."
                        className="border-none bg-transparent shadow-none"
                      />
                    </td>
                  </tr>
                ) : items.map((d) => {
                  const c = d.contract;
                  return (
                    <tr key={d.id} className="hover:bg-slate-50/80 dark:hover:bg-slate-800/40">
                      <td className="py-3 px-4">
                        <div className="font-mono font-bold text-slate-900 dark:text-white">{d.disbursement_number}</div>
                        <div className="text-[10px] text-slate-400 font-mono">{c?.reference} · {c?.application?.reference}</div>
                      </td>
                      <td className="py-3 px-4">
                        <div className="font-bold text-slate-900 dark:text-white">{c?.customer?.name}</div>
                        <div className="text-[10px] text-slate-400 font-mono">{c?.customer?.customer_code} · {c?.customer?.phone}</div>
                      </td>
                      <td className="py-3 px-4">
                        <Badge variant="outline" className="capitalize">{PRODUCT_LABELS[c?.product] || c?.product}</Badge>
                      </td>
                      <td className="py-3 px-4 text-slate-600 dark:text-slate-300">{d.branch?.name || "—"}</td>
                      <td className="py-3 px-4 text-right font-bold financial-value text-slate-800 dark:text-slate-200">
                        {formatCurrency(Number(d.amount))}
                      </td>
                      <td className="py-3 px-4 text-slate-500">{d.requested_at ? formatDate(d.requested_at) : "—"}</td>
                      <td className="py-3 px-4">
                        <Badge variant={STATUS_VARIANT[d.status] || "outline"} className="capitalize">{d.status.replaceAll("_", " ")}</Badge>
                        {d.failure_reason && <div className="text-[10px] text-rose-500 mt-0.5 max-w-[140px] truncate" title={d.failure_reason}>{d.failure_reason}</div>}
                      </td>
                      <td className="py-3 px-4 text-right space-x-1">
                        {canApprove && d.status === "pending_verification" && (
                          <Button size="sm" variant="outline" className="h-7 text-[11px]" disabled={busyId === d.id} onClick={() => act(d.id, "authorize")}>
                            Authorize
                          </Button>
                        )}
                        {canApprove && d.status === "authorized" && (
                          <Button size="sm" className="h-7 text-[11px] bg-emerald-600 hover:bg-emerald-700 text-white" disabled={busyId === d.id} onClick={() => act(d.id, "execute")}>
                            Disburse
                          </Button>
                        )}
                        {["pending_verification", "authorized"].includes(d.status) && (
                          <>
                            <Button size="sm" variant="outline" className="h-7 text-[11px] text-rose-600" disabled={busyId === d.id} onClick={() => { setReasonFor({ id: d.id, action: "fail" }); setReason(""); }}>
                              Fail
                            </Button>
                            <Button size="sm" variant="ghost" className="h-7 text-[11px]" disabled={busyId === d.id} onClick={() => { setReasonFor({ id: d.id, action: "cancel" }); setReason(""); }}>
                              Cancel
                            </Button>
                          </>
                        )}
                      </td>
                    </tr>
                  );
                })}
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

        {/* New Disbursement Dialog */}
        <Dialog open={isCreateOpen} onOpenChange={setIsCreateOpen}>
          <DialogContent className="max-w-lg">
            <DialogHeader>
              <DialogTitle>New Disbursement Request</DialogTitle>
            </DialogHeader>
            <div className="space-y-3">
              <div>
                <label className="text-xs font-semibold text-slate-500">Approved Application</label>
                <select
                  className="mt-1 flex h-10 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm dark:border-slate-800 dark:bg-slate-900"
                  value={form.financing_application_id || ""}
                  onChange={(e) => {
                    const app = applications.find((a) => String(a.id) === e.target.value);
                    setForm((f) => ({
                      ...f,
                      financing_application_id: e.target.value,
                      principal_amount: app ? String(app.requested_amount ?? "") : f.principal_amount,
                    }));
                  }}
                >
                  <option value="">Select application…</option>
                  {applications.map((a) => (
                    <option key={a.id} value={a.id}>
                      {a.reference} — {a.customer?.name} — {PRODUCT_LABELS[a.product] || a.product} — {a.currency_code} {a.requested_amount}
                    </option>
                  ))}
                </select>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className="text-xs font-semibold text-slate-500">Principal (cash released)</label>
                  <Input type="number" min="1" value={form.principal_amount || ""} onChange={(e) => setForm((f) => ({ ...f, principal_amount: e.target.value }))} />
                </div>
                <div>
                  <label className="text-xs font-semibold text-slate-500">Profit / markup</label>
                  <Input type="number" min="0" value={form.profit_amount || ""} onChange={(e) => setForm((f) => ({ ...f, profit_amount: e.target.value }))} />
                </div>
                <div>
                  <label className="text-xs font-semibold text-slate-500">Installments</label>
                  <Input type="number" min="1" value={form.number_of_installments || ""} onChange={(e) => setForm((f) => ({ ...f, number_of_installments: e.target.value }))} />
                </div>
                <div>
                  <label className="text-xs font-semibold text-slate-500">Frequency</label>
                  <select
                    className="mt-1 flex h-10 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm dark:border-slate-800 dark:bg-slate-900"
                    value={form.frequency || "weekly"}
                    onChange={(e) => setForm((f) => ({ ...f, frequency: e.target.value }))}
                  >
                    <option value="weekly">Weekly</option>
                    <option value="biweekly">Bi-weekly</option>
                    <option value="monthly">Monthly</option>
                  </select>
                </div>
                <div>
                  <label className="text-xs font-semibold text-slate-500">Start date</label>
                  <Input type="date" value={form.start_date || ""} onChange={(e) => setForm((f) => ({ ...f, start_date: e.target.value }))} />
                </div>
                <div>
                  <label className="text-xs font-semibold text-slate-500">Payment channel</label>
                  <select
                    className="mt-1 flex h-10 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm dark:border-slate-800 dark:bg-slate-900"
                    value={form.payment_channel || "cash"}
                    onChange={(e) => setForm((f) => ({ ...f, payment_channel: e.target.value }))}
                  >
                    <option value="cash">Cash</option>
                    <option value="bank">Bank</option>
                    <option value="mobile_banking">Mobile banking</option>
                    <option value="other">Other</option>
                  </select>
                </div>
              </div>
              <div className="rounded-xl bg-slate-50 p-3 text-sm dark:bg-slate-900/60">
                <div className="flex justify-between"><span className="text-slate-500">Principal</span><span className="font-semibold">{formatCurrency(principal)}</span></div>
                <div className="flex justify-between"><span className="text-slate-500">Profit</span><span className="font-semibold">{formatCurrency(profit)}</span></div>
                <div className="flex justify-between border-t border-slate-200 pt-1 mt-1 dark:border-slate-700"><span className="font-bold">Total payable</span><span className="font-bold text-brand-700 dark:text-brand-300">{formatCurrency(computedTotal)}</span></div>
              </div>
              <div className="flex justify-end gap-2 pt-2">
                <Button variant="outline" onClick={() => setIsCreateOpen(false)}>Cancel</Button>
                <Button onClick={submitCreate} disabled={busyId === -1}>{busyId === -1 ? "Creating…" : "Create Request"}</Button>
              </div>
            </div>
          </DialogContent>
        </Dialog>

        {/* Reason Dialog */}
        <Dialog open={!!reasonFor} onOpenChange={(o) => !o && setReasonFor(null)}>
          <DialogContent className="max-w-sm">
            <DialogHeader>
              <DialogTitle>{reasonFor?.action === "fail" ? "Mark as Failed" : "Cancel Disbursement"}</DialogTitle>
            </DialogHeader>
            <div className="space-y-3">
              <Input placeholder="Reason (required)" value={reason} onChange={(e) => setReason(e.target.value)} />
              <div className="flex justify-end gap-2">
                <Button variant="outline" onClick={() => setReasonFor(null)}>Back</Button>
                <Button variant={reasonFor?.action === "fail" ? "danger" : "default"} onClick={submitReason} disabled={!reason.trim() || busyId === reasonFor?.id}>
                  Confirm
                </Button>
              </div>
            </div>
          </DialogContent>
        </Dialog>
      </div>
    </ErrorBoundary>
  );
};

export default DisbursementsPage;
