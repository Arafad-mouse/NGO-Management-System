import React, { useCallback, useEffect, useState } from "react";
import { api } from "@/lib/api";
import { useBranchStore } from "@/store";
import { formatCurrency, formatDate } from "@/lib/utils";
import { Card, CardHeader, CardTitle } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Badge } from "@/components/ui/badge";
import { Search, CalendarCheck, Clock, CheckCircle2, AlertTriangle, Calendar } from "@/lib/icons";
import { TableSkeleton, CardSkeleton } from "@/components/ui/loading-state";
import { EmptyState } from "@/components/ui/empty-state";
import { ErrorBoundary } from "@/components/ui/error-state";

const STATUS_VARIANT: Record<string, "default" | "secondary" | "destructive" | "outline" | "warning" | "success" | "info"> = {
  pending: "warning",
  partial: "info",
  paid: "success",
  overdue: "destructive",
};

const PRODUCT_LABELS: Record<string, string> = {
  murabaha: "Murabaha",
  ijara: "Ijara",
  musharaka: "Musharaka",
  standard: "Standard",
};

export const SchedulesPage: React.FC = () => {
  const { branches } = useBranchStore();
  const [items, setItems] = useState<any[]>([]);
  const [summary, setSummary] = useState<any>(null);
  const [meta, setMeta] = useState({ currentPage: 1, lastPage: 1, total: 0 });
  const [search, setSearch] = useState("");
  const [statusFilter, setStatusFilter] = useState("all");
  const [productFilter, setProductFilter] = useState("all");
  const [branchFilter, setBranchFilter] = useState("all");
  const [page, setPage] = useState(1);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    setIsLoading(true);
    setError("");
    try {
      const params: Record<string, string | number> = { page, per_page: 20 };
      if (search) params.search = search;
      if (statusFilter !== "all") params.status = statusFilter;
      if (productFilter !== "all") params.product = productFilter;
      if (branchFilter !== "all") params.branch_id = branchFilter;
      const [listRes, sumRes] = await Promise.all([
        api.schedules.list(params),
        api.schedules.summary(branchFilter === "all" ? null : branchFilter),
      ]);
      setItems(listRes.data || []);
      setMeta({ currentPage: listRes.meta?.currentPage ?? 1, lastPage: listRes.meta?.lastPage ?? 1, total: listRes.meta?.total ?? 0 });
      setSummary(sumRes.data || null);
    } catch (e: any) {
      setError(e?.message || "Could not load schedules.");
    } finally {
      setIsLoading(false);
    }
  }, [search, statusFilter, productFilter, branchFilter, page]);

  useEffect(() => {
    const t = setTimeout(load, 300);
    return () => clearTimeout(t);
  }, [load]);

  const kpis = [
    { label: "Total Installments", value: summary?.totalInstallments ?? 0, icon: Calendar, tone: "text-slate-600" },
    { label: "Due Today", value: summary?.dueToday ?? 0, icon: Clock, tone: "text-amber-600" },
    { label: "Upcoming", value: summary?.upcoming ?? 0, icon: CalendarCheck, tone: "text-blue-600" },
    { label: "Paid", value: summary?.paid ?? 0, icon: CheckCircle2, tone: "text-emerald-600" },
    { label: "Partially Paid", value: summary?.partiallyPaid ?? 0, icon: AlertTriangle, tone: "text-sky-600" },
    { label: "Outstanding", value: summary?.outstanding ?? 0, icon: Clock, tone: "text-rose-600" },
  ];

  if (isLoading && items.length === 0) {
    return (
      <div className="space-y-6 pb-12">
        <div className="h-8 w-64 animate-pulse rounded-xl bg-slate-200 dark:bg-slate-800" />
        <CardSkeleton count={3} />
        <TableSkeleton rows={5} cols={8} />
      </div>
    );
  }

  return (
    <ErrorBoundary fallbackTitle="Repayment Schedules Error">
      <div className="space-y-6 animate-fade-in pb-12">
        <div>
          <h1 className="text-2xl sm:text-3xl font-extrabold tracking-tight text-slate-900 dark:text-white">
            Repayment Schedules
          </h1>
          <p className="text-xs sm:text-sm text-slate-500 dark:text-slate-400 mt-1">
            Contract-linked installment obligations across Murabaha, Ijara and standard financing.
          </p>
        </div>

        {error && <div className="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300">{error}</div>}

        <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-4">
          {kpis.map((k) => (
            <div key={k.label} className="rounded-2xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900">
              <k.icon className={`h-5 w-5 ${k.tone}`} />
              <div className="mt-2 text-xl font-extrabold text-slate-900 dark:text-white financial-value">{k.value}</div>
              <div className="text-[10px] font-semibold uppercase tracking-wider text-slate-400">{k.label}</div>
            </div>
          ))}
        </div>

        <Card className="rounded-2xl p-4">
          <div className="grid grid-cols-1 sm:grid-cols-5 gap-3">
            <div className="sm:col-span-2">
              <Input
                placeholder="Search customer, loan or contract…"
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
              <option value="pending">Pending</option>
              <option value="partial">Partial</option>
              <option value="paid">Paid</option>
              <option value="overdue">Overdue</option>
            </select>
            <select
              value={productFilter}
              onChange={(e) => { setProductFilter(e.target.value); setPage(1); }}
              className="flex h-10 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-medium dark:border-slate-800 dark:bg-slate-900"
            >
              <option value="all">All Products</option>
              {Object.entries(PRODUCT_LABELS).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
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
            <CardTitle className="text-sm font-bold">Installment Schedule ({meta.total})</CardTitle>
          </CardHeader>
          <div className="overflow-x-auto">
            <table className="w-full text-xs">
              <thead>
                <tr className="border-b border-slate-200 dark:border-slate-800 text-slate-400 text-[11px] uppercase tracking-wider text-left bg-slate-50/50 dark:bg-slate-900/50">
                  <th className="py-3 px-4 font-medium">Customer</th>
                  <th className="py-3 px-4 font-medium">Contract / Loan</th>
                  <th className="py-3 px-4 font-medium">Product</th>
                  <th className="py-3 px-4 font-medium">#</th>
                  <th className="py-3 px-4 font-medium">Due Date</th>
                  <th className="py-3 px-4 font-medium text-right">Scheduled</th>
                  <th className="py-3 px-4 font-medium text-right">Paid</th>
                  <th className="py-3 px-4 font-medium text-right">Outstanding</th>
                  <th className="py-3 px-4 font-medium">Status</th>
                  <th className="py-3 px-4 font-medium">Branch</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                {items.length === 0 ? (
                  <tr>
                    <td colSpan={10} className="py-2">
                      <EmptyState
                        variant="general"
                        title="No Scheduled Installments"
                        description="Installments appear here once financing contracts are disbursed."
                        className="border-none bg-transparent shadow-none"
                      />
                    </td>
                  </tr>
                ) : items.map((i) => (
                  <tr key={i.installmentId} className="hover:bg-slate-50/80 dark:hover:bg-slate-800/40">
                    <td className="py-3 px-4">
                      <div className="font-bold text-slate-900 dark:text-white">{i.customerName}</div>
                      <div className="text-[10px] text-slate-400 font-mono">{i.customerCode}</div>
                    </td>
                    <td className="py-3 px-4">
                      <div className="font-mono font-medium text-slate-700 dark:text-slate-300">{i.loanNumber}</div>
                      {i.contractReference && <div className="text-[10px] text-slate-400 font-mono">{i.contractReference}</div>}
                    </td>
                    <td className="py-3 px-4"><Badge variant="outline" className="capitalize">{PRODUCT_LABELS[i.product] || i.product}</Badge></td>
                    <td className="py-3 px-4 font-mono">{i.installmentNo}</td>
                    <td className="py-3 px-4 text-slate-600 dark:text-slate-300">{i.dueDate ? formatDate(i.dueDate) : "—"}</td>
                    <td className="py-3 px-4 text-right font-semibold financial-value">{formatCurrency(Number(i.expectedAmount))}</td>
                    <td className="py-3 px-4 text-right financial-value text-emerald-700 dark:text-emerald-400">{formatCurrency(Number(i.paidAmount))}</td>
                    <td className="py-3 px-4 text-right font-bold financial-value text-slate-800 dark:text-slate-200">{formatCurrency(Number(i.remainingAmount))}</td>
                    <td className="py-3 px-4"><Badge variant={STATUS_VARIANT[i.status] || "outline"} className="capitalize">{i.status}</Badge></td>
                    <td className="py-3 px-4 text-slate-500">{i.branchName}</td>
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
      </div>
    </ErrorBoundary>
  );
};

export default SchedulesPage;
