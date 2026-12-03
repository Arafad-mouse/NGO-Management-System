import React, { useCallback, useEffect, useState } from "react";
import { api } from "@/lib/api";
import { useBranchStore } from "@/store";
import { formatCurrency, formatDate } from "@/lib/utils";
import { Card, CardHeader, CardTitle, CardContent } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import {
  CalendarCheck,
  Search,
  HandCoins,
  Clock,
  Building,
} from "@/lib/icons";
import { CombinedCollectionModal } from "@/components/collection/CombinedCollectionModal";
import { TableSkeleton, CardSkeleton } from "@/components/ui/loading-state";
import { EmptyState } from "@/components/ui/empty-state";
import { ErrorBoundary } from "@/components/ui/error-state";

export const DuePage: React.FC = () => {
  const { branches } = useBranchStore();
  const [selectedBranch, setSelectedBranch] = useState("all");
  const [search, setSearch] = useState("");
  const [collectTarget, setCollectTarget] = useState<any | null>(null);
  const [items, setItems] = useState<any[]>([]);
  const [meta, setMeta] = useState({ currentPage: 1, lastPage: 1, total: 0 });
  const [page, setPage] = useState(1);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    setIsLoading(true);
    setError("");
    try {
      const res = await api.due.list({
        page,
        per_page: 50,
        branch_id: selectedBranch === "all" ? undefined : selectedBranch,
        search: search || undefined,
      });
      setItems(res.data || []);
      setMeta({ currentPage: res.meta?.currentPage ?? 1, lastPage: res.meta?.lastPage ?? 1, total: res.meta?.total ?? 0 });
    } catch (e: any) {
      setError(e?.message || "Could not load due installments.");
    } finally {
      setIsLoading(false);
    }
  }, [selectedBranch, search, page]);

  useEffect(() => {
    const t = setTimeout(load, 300);
    return () => clearTimeout(t);
  }, [load]);

  const totalOutstanding = items.reduce((s, i) => s + Number(i.remainingAmount || 0), 0);
  const totalExpected = items.reduce((s, i) => s + Number(i.expectedAmount || 0), 0);
  const customersDue = new Set(items.map((i) => i.customerId)).size;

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
    <ErrorBoundary fallbackTitle="Due Installments Error">
      <div className="space-y-6 animate-fade-in pb-12">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <div className="flex items-center gap-2">
            <h1 className="text-2xl sm:text-3xl font-extrabold tracking-tight text-slate-900 dark:text-white">
              Today's Due Installments
            </h1>
            <Badge variant="warning" className="text-xs font-semibold">
              Action Required
            </Badge>
          </div>
          <p className="text-xs sm:text-sm text-slate-500 dark:text-slate-400 mt-1">
            Real-time tracking of scheduled loan installment and savings recoveries for today.
          </p>
        </div>
      </div>

      {error && <div className="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300">{error}</div>}

      {/* Summary KPI Cards */}
      <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div className="rounded-2xl border border-amber-200 bg-amber-50/60 p-5 dark:border-amber-900/50 dark:bg-amber-950/30">
          <span className="text-xs font-bold uppercase tracking-wider text-amber-800 dark:text-amber-300">
            Total Outstanding Today
          </span>
          <div className="text-2xl sm:text-3xl font-extrabold text-amber-950 dark:text-amber-100 financial-value mt-1">
            {formatCurrency(totalOutstanding)}
          </div>
          <span className="text-xs text-amber-700/80 mt-1 block">
            {customersDue} borrower accounts pending recovery
          </span>
        </div>

        <div className="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
          <span className="text-xs font-bold uppercase tracking-wider text-slate-500">
            Expected Financing Installments
          </span>
          <div className="text-2xl sm:text-3xl font-extrabold text-slate-900 dark:text-white financial-value mt-1">
            {formatCurrency(totalExpected)}
          </div>
          <span className="text-xs text-slate-400 mt-1 block">Principal & Profit share</span>
        </div>

        <div className="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
          <span className="text-xs font-bold uppercase tracking-wider text-slate-500">
            Pending Due Recoveries
          </span>
          <div className="text-2xl sm:text-3xl font-extrabold text-brand-700 dark:text-brand-300 financial-value mt-1">
            {meta.total}
          </div>
          <span className="text-xs text-slate-400 mt-1 block">Installments due or overdue</span>
        </div>
      </div>

      {/* Filter and Search */}
      <Card className="rounded-2xl p-4">
        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <div className="sm:col-span-2">
            <Input
              placeholder="Search due customer by name, ID (CUS-1024), or phone..."
              value={search}
              onChange={(e) => { setSearch(e.target.value); setPage(1); }}
              leftIcon={<Search className="h-4 w-4" />}
            />
          </div>

          <div>
            <select
              value={selectedBranch}
              onChange={(e) => { setSelectedBranch(e.target.value); setPage(1); }}
              className="flex h-10 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-medium dark:border-slate-800 dark:bg-slate-900"
            >
              <option value="all">All Branches</option>
              {branches.map((b) => (
                <option key={b.id} value={b.id}>
                  {b.name}
                </option>
              ))}
            </select>
          </div>
        </div>
      </Card>

      {/* Due List Table */}
      <Card className="rounded-2xl overflow-hidden">
        <CardHeader className="pb-3 border-b border-slate-100 dark:border-slate-800">
          <CardTitle className="text-sm font-bold flex items-center justify-between">
            <span>Pending Due Recoveries ({meta.total})</span>
            <span className="text-xs text-slate-400 font-normal">
              Click 'Collect' to open dual account settlement modal
            </span>
          </CardTitle>
        </CardHeader>

        <div className="overflow-x-auto">
          <table className="w-full text-xs">
            <thead>
              <tr className="border-b border-slate-200 dark:border-slate-800 text-slate-400 text-[11px] uppercase tracking-wider text-left bg-slate-50/50 dark:bg-slate-900/50">
                <th className="py-3 px-4 font-medium">Customer Profile</th>
                <th className="py-3 px-4 font-medium">Loan / Contract</th>
                <th className="py-3 px-4 font-medium">Installment #</th>
                <th className="py-3 px-4 font-medium">Due Date</th>
                <th className="py-3 px-4 font-medium">Expected</th>
                <th className="py-3 px-4 font-medium">Outstanding</th>
                <th className="py-3 px-4 font-medium">Status</th>
                <th className="py-3 px-4 font-medium text-right">Action</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
              {items.length === 0 ? (
                <tr>
                  <td colSpan={8} className="py-2">
                    <EmptyState
                      variant="collections"
                      title={search ? "No Due Installments Match Search" : "All Dues Collected for Today!"}
                      description={
                        search
                          ? `No pending recovery found for "${search}". Try searching with another name or ID.`
                          : "Great work! There are no outstanding member dues pending recovery for today."
                      }
                      actionText={search ? "Clear Search" : undefined}
                      onAction={search ? () => setSearch("") : undefined}
                      className="border-none bg-transparent shadow-none"
                    />
                  </td>
                </tr>
              ) : (
                items.map((item) => (
                  <tr key={item.installmentId} className="hover:bg-slate-50/80 dark:hover:bg-slate-800/40">
                    <td className="py-3 px-4">
                      <div className="font-bold text-slate-900 dark:text-white">
                        {item.customerName}
                      </div>
                      <div className="text-[10px] text-slate-400 font-mono">
                        {item.customerCode} • {item.phone}
                      </div>
                    </td>

                    <td className="py-3 px-4">
                      <div className="font-mono font-medium text-slate-700 dark:text-slate-300">{item.loanNumber}</div>
                      <div className="text-[10px] text-slate-400">{item.branchName}</div>
                    </td>

                    <td className="py-3 px-4 font-mono font-medium text-slate-700 dark:text-slate-300">
                      #{item.installmentNo}
                    </td>

                    <td className="py-3 px-4 text-slate-600 dark:text-slate-300">
                      {item.dueDate ? formatDate(item.dueDate) : "—"}
                    </td>

                    <td className="py-3 px-4 font-semibold financial-value text-slate-800 dark:text-slate-200">
                      {formatCurrency(Number(item.expectedAmount))}
                    </td>

                    <td className="py-3 px-4 font-bold financial-value text-amber-800 dark:text-amber-300">
                      {formatCurrency(Number(item.remainingAmount))}
                    </td>

                    <td className="py-3 px-4">
                      <Badge variant={item.status === "overdue" ? "destructive" : "warning"}>
                        {item.status}
                      </Badge>
                    </td>

                    <td className="py-3 px-4 text-right">
                      <Button
                        size="sm"
                        variant="default"
                        className="bg-brand-700 hover:bg-brand-800 text-white font-semibold h-8 text-xs gap-1.5"
                        onClick={() => setCollectTarget(item)}
                      >
                        <HandCoins className="h-3.5 w-3.5" /> Collect
                      </Button>
                    </td>
                  </tr>
                ))
              )}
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

      {/* Collection Modal Trigger */}
      <CombinedCollectionModal
        isOpen={!!collectTarget}
        onClose={() => setCollectTarget(null)}
        dueItem={collectTarget}
      />
    </div>
    </ErrorBoundary>
  );
};
