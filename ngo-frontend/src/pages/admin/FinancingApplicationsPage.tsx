import React, { useCallback, useEffect, useState } from "react";
import { useNavigate } from "react-router-dom";
import { api } from "@/lib/api";
import type { FinancingApplication, FinancingApplicationStatus, FinancingApplicationSummary, FinancingProduct } from "@/types/financing";
import { useAuthStore, useBranchStore } from "@/store";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { StatCard } from "@/components/ui/stat-card";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Badge } from "@/components/ui/badge";
import { EmptyState, Skeleton } from "@/components/ui/empty-state";
import { ErrorState } from "@/components/ui/error-state";
import { Search, Plus, FileCheck2, Eye } from "@/lib/icons";

const PRODUCTS: { value: FinancingProduct; label: string }[] = [
  { value: "murabaha", label: "Murabaha" },
  { value: "ijara", label: "Ijara" },
  { value: "musharaka", label: "Musharaka" },
];

const STATUSES: FinancingApplicationStatus[] = [
  "draft", "submitted", "under_review", "returned_for_correction",
  "resubmitted", "approved", "rejected", "cancelled",
];

const statusClass = (status: string) => {
  if (["approved"].includes(status)) return "bg-[#EBF9BB] text-[#0C0D19]";
  if (["submitted", "resubmitted", "under_review"].includes(status)) return "bg-indigo-100 text-indigo-900";
  if (["returned_for_correction"].includes(status)) return "bg-amber-100 text-amber-900";
  if (["rejected", "cancelled"].includes(status)) return "bg-rose-100 text-rose-800";
  return "bg-slate-100 text-slate-700";
};

const statusLabel = (status: string) => status.replaceAll("_", " ");
const productLabel = (product: string) => product.charAt(0).toUpperCase() + product.slice(1);
const money = (value: string | null | undefined, currency: string) =>
  value === null || value === undefined ? "—" : `${currency} ${value}`;

export const FinancingApplicationsPage: React.FC = () => {
  const navigate = useNavigate();
  const user = useAuthStore((state) => state.user);
  const branches = useBranchStore((state) => state.branches);
  const [applications, setApplications] = useState<FinancingApplication[]>([]);
  const [summary, setSummary] = useState<FinancingApplicationSummary | null>(null);
  const [search, setSearch] = useState("");
  const [branchId, setBranchId] = useState("");
  const [status, setStatus] = useState("");
  const [product, setProduct] = useState("");
  const [customerType, setCustomerType] = useState("");
  const [dateFrom, setDateFrom] = useState("");
  const [dateTo, setDateTo] = useState("");
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const basePath = user?.role === "staff" ? "/staff" : "/admin";
  const detailPath = (id: string) => `${basePath}/financing-applications/${id}`;

  const refresh = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const [result, stats] = await Promise.all([
        api.financingApplications.list({
          search: search || undefined,
          branch_id: branchId || undefined,
          status: status || undefined,
          product: product || undefined,
          customer_type: customerType || undefined,
          date_from: dateFrom || undefined,
          date_to: dateTo || undefined,
          per_page: 25,
          page,
        }),
        api.financingApplications.summary(),
      ]);
      setApplications(result.data || []);
      setLastPage(result.meta?.lastPage || 1);
      setSummary(stats.data || null);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Financing application services are unavailable.");
    } finally {
      setLoading(false);
    }
  }, [search, branchId, status, product, customerType, dateFrom, dateTo, page]);

  useEffect(() => {
    const timeout = window.setTimeout(() => void refresh(), search ? 250 : 0);
    return () => window.clearTimeout(timeout);
  }, [refresh, search]);

  useEffect(() => {
    setPage(1);
  }, [search, branchId, status, product, customerType, dateFrom, dateTo]);

  if (error && !applications.length && !summary) {
    return <div className="p-5 sm:p-6"><ErrorState title="Financing applications unavailable" message={error} errorCode="FINANCING_API_UNAVAILABLE" onRetry={() => void refresh()} showFallbackToDemo={false} /></div>;
  }

  return (
    <div className="space-y-5 p-4 sm:p-6">
      <header className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <h1 className="text-2xl font-extrabold text-slate-900 dark:text-white">Financing Applications</h1>
          <p className="mt-1 max-w-2xl text-sm leading-6 text-slate-600 dark:text-slate-300">Register, assess, review and track Murabaha, Ijara and Musharaka financing requests.</p>
        </div>
        <Button className="bg-[#D2F55C] text-[#0C0D19] hover:bg-[#C6E643]" onClick={() => navigate(`${basePath}/financing-applications/new`)}><Plus className="mr-1 h-4 w-4" /> New Application</Button>
      </header>

      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        {loading && !summary ? <>{[0, 1, 2, 3].map((key) => <Skeleton key={key} className="h-32 rounded-xl" />)}</> : <>
          <StatCard title="Total Applications" value={summary?.total ?? "—"} subtitle="All financing requests" />
          <StatCard title="In Pipeline" value={summary?.activePipeline ?? "—"} subtitle="Draft through resubmitted" />
          <StatCard title="Awaiting Approval" value={summary?.awaitingApproval ?? "—"} subtitle="Submitted and resubmitted" />
          <StatCard title="Under Review" value={summary?.underReview ?? "—"} subtitle="With a reviewer" />
        </>}
      </div>

      {error && <div role="status" className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">{error}</div>}

      <Card className="rounded-2xl">
        <CardHeader className="gap-4">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <CardTitle className="flex items-center gap-2 text-base"><FileCheck2 className="h-4 w-4 text-[#6D6E75]" /> Application Directory</CardTitle>
            <label className="relative w-full sm:max-w-sm"><span className="sr-only">Search applications</span><Search aria-hidden="true" className="absolute left-3 top-3 h-4 w-4 text-slate-400" /><Input className="h-10 pl-9" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Search reference, customer or phone" /></label>
          </div>
          <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-6">
            {user?.role === "admin" && <label className="text-xs font-medium text-slate-600">Branch<select aria-label="Filter by branch" value={branchId} onChange={(event) => setBranchId(event.target.value)} className="mt-1 h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900"><option value="">All branches</option>{branches.map((branch) => <option key={branch.id} value={branch.id}>{branch.name}</option>)}</select></label>}
            <label className="text-xs font-medium text-slate-600">Product<select aria-label="Filter by product" value={product} onChange={(event) => setProduct(event.target.value)} className="mt-1 h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900"><option value="">All products</option>{PRODUCTS.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}</select></label>
            <label className="text-xs font-medium text-slate-600">Status<select aria-label="Filter by status" value={status} onChange={(event) => setStatus(event.target.value)} className="mt-1 h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900"><option value="">All statuses</option>{STATUSES.map((value) => <option key={value} value={value}>{statusLabel(value)}</option>)}</select></label>
            <label className="text-xs font-medium text-slate-600">Customer type<select aria-label="Filter by customer type" value={customerType} onChange={(event) => setCustomerType(event.target.value)} className="mt-1 h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900"><option value="">All types</option><option value="individual">Individual</option><option value="business">Business</option></select></label>
            <label className="text-xs font-medium text-slate-600">From<input type="date" aria-label="From date" value={dateFrom} onChange={(event) => setDateFrom(event.target.value)} className="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
            <label className="text-xs font-medium text-slate-600">To<input type="date" aria-label="To date" value={dateTo} onChange={(event) => setDateTo(event.target.value)} className="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
          </div>
        </CardHeader>
        <CardContent>
          {loading && !applications.length ? <div className="space-y-2">{[0, 1, 2].map((key) => <Skeleton key={key} className="h-14 rounded-lg" />)}</div> : applications.length ? <>
            <div className="hidden overflow-x-auto md:block">
              <table className="w-full min-w-[980px] text-left text-sm">
                <thead className="border-b border-slate-100 text-xs text-slate-500 dark:border-slate-800"><tr>{["Reference", "Customer", "Product", "Requested", "Branch", "Officer", "Documents", "Status", "Actions"].map((heading) => <th key={heading} className="px-3 py-3 font-semibold">{heading}</th>)}</tr></thead>
                <tbody className="divide-y divide-slate-100 dark:divide-slate-800">{applications.map((application) => <tr key={application.id} className="hover:bg-slate-50/70 dark:hover:bg-slate-800/30">
                  <td className="px-3 py-3 font-mono text-xs">{application.reference}</td>
                  <td className="px-3 py-3"><button className="text-left font-semibold hover:underline" onClick={() => navigate(detailPath(application.id))}>{application.customer?.name || "—"}</button><p className="text-xs text-slate-500">{application.customer?.phone || ""} · {application.customerType}</p></td>
                  <td className="px-3 py-3">{productLabel(application.product)}</td>
                  <td className="px-3 py-3">{money(application.requestedAmount, application.currencyCode)}</td>
                  <td className="px-3 py-3">{application.branch?.name || branches.find((branch) => String(branch.id) === application.branchId)?.name || "—"}</td>
                  <td className="px-3 py-3">{application.assignedOfficer?.name || "—"}</td>
                  <td className="px-3 py-3">{application.documentsCount ?? 0}</td>
                  <td className="px-3 py-3"><Badge className={`capitalize ${statusClass(application.status)}`}>{statusLabel(application.status)}</Badge></td>
                  <td className="px-3 py-3"><Button variant="ghost" size="icon" aria-label={`View ${application.reference}`} onClick={() => navigate(detailPath(application.id))}><Eye className="h-4 w-4" /></Button></td>
                </tr>)}</tbody>
              </table>
            </div>
            <div className="space-y-3 md:hidden">{applications.map((application) => <article key={application.id} className="rounded-xl border border-slate-200 p-4 dark:border-slate-700">
              <div className="flex items-start justify-between gap-3"><div className="min-w-0"><p className="font-semibold">{application.customer?.name || application.reference}</p><p className="font-mono text-xs text-slate-500">{application.reference} · {productLabel(application.product)}</p></div><Badge className={`shrink-0 capitalize ${statusClass(application.status)}`}>{statusLabel(application.status)}</Badge></div>
              <p className="mt-3 text-sm text-slate-600 dark:text-slate-300">{money(application.requestedAmount, application.currencyCode)} · {application.branch?.name || "—"}</p>
              <div className="mt-3"><Button variant="outline" size="sm" onClick={() => navigate(detailPath(application.id))}>View application</Button></div>
            </article>)}</div>
            <div className="mt-4 flex items-center justify-between gap-3 text-sm text-slate-500"><span>Page {page} of {lastPage}</span><div className="flex gap-2"><Button size="sm" variant="outline" disabled={page <= 1 || loading} onClick={() => setPage((current) => current - 1)}>Previous</Button><Button size="sm" variant="outline" disabled={page >= lastPage || loading} onClick={() => setPage((current) => current + 1)}>Next</Button></div></div>
          </> : <EmptyState title="No financing applications" description="Search filters may be limiting the results, or no applications have been registered yet." variant="general" actionText="New Application" onAction={() => navigate(`${basePath}/financing-applications/new`)} />}
        </CardContent>
      </Card>
    </div>
  );
};
