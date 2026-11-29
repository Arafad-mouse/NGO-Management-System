import React, { useCallback, useEffect, useMemo, useState } from "react";
import { useNavigate } from "react-router-dom";
import { api } from "@/lib/api";
import type { CollateralAsset, CollateralCategory, CollateralStatus, CollateralSummary } from "@/types/collateral";
import { useAuthStore, useBranchStore } from "@/store";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { StatCard } from "@/components/ui/stat-card";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Badge } from "@/components/ui/badge";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { EmptyState, Skeleton } from "@/components/ui/empty-state";
import { ErrorState } from "@/components/ui/error-state";
import { toast } from "@/components/ui/toast-system";
import { Search, Plus, Vault, Eye } from "@/lib/icons";

const CATEGORIES: { value: CollateralCategory; label: string }[] = [
  { value: "vehicle", label: "Vehicle" },
  { value: "real_estate", label: "Real estate" },
  { value: "machinery", label: "Machinery" },
  { value: "valuable", label: "Valuables" },
  { value: "other", label: "Other" },
];

const STATUSES: CollateralStatus[] = ["draft", "pending_verification", "available", "pledged", "under_review", "released", "rejected"];

const statusClass = (status: string) => {
  if (["available", "released"].includes(status)) return "bg-[#EBF9BB] text-[#0C0D19]";
  if (["pending_verification", "under_review"].includes(status)) return "bg-amber-100 text-amber-900";
  if (["pledged"].includes(status)) return "bg-indigo-100 text-indigo-900";
  if (["rejected"].includes(status)) return "bg-rose-100 text-rose-800";
  return "bg-slate-100 text-slate-700";
};

const statusLabel = (status: string) => status.replaceAll("_", " ");
const canReviewRole = (role?: string) => ["admin", "manager"].includes(String(role));
const money = (value: string | null | undefined, currency: string) =>
  value === null || value === undefined ? "—" : `${currency} ${value}`;

export const CollateralPage: React.FC = () => {
  const navigate = useNavigate();
  const user = useAuthStore((state) => state.user);
  const branches = useBranchStore((state) => state.branches);
  const [assets, setAssets] = useState<CollateralAsset[]>([]);
  const [summary, setSummary] = useState<CollateralSummary | null>(null);
  const [customers, setCustomers] = useState<any[]>([]);
  const [currencies, setCurrencies] = useState<string[]>(["USD"]);
  const [search, setSearch] = useState("");
  const [branchId, setBranchId] = useState("");
  const [status, setStatus] = useState("");
  const [category, setCategory] = useState("");
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [registerOpen, setRegisterOpen] = useState(false);
  const [form, setForm] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);
  const [reviewTarget, setReviewTarget] = useState<CollateralAsset | null>(null);
  const [reviewStatus, setReviewStatus] = useState("available");
  const [reviewNotes, setReviewNotes] = useState("");
  const profilePath = (id: string) => `${user?.role === "staff" ? "/staff" : "/admin"}/collateral/${id}`;

  const refresh = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const [result, stats] = await Promise.all([
        api.collaterals.list({
          search: search || undefined,
          branch_id: branchId || undefined,
          status: status || undefined,
          category: category || undefined,
          per_page: 25,
          page,
        }),
        api.collaterals.summary(),
      ]);
      setAssets(result.data || []);
      setLastPage(result.meta?.lastPage || 1);
      setSummary(stats.data || null);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Collateral services are unavailable.");
    } finally {
      setLoading(false);
    }
  }, [search, branchId, status, category, page]);

  useEffect(() => {
    const timeout = window.setTimeout(() => void refresh(), search ? 250 : 0);
    return () => window.clearTimeout(timeout);
  }, [refresh, search]);

  useEffect(() => {
    setPage(1);
  }, [search, branchId, status, category]);

  useEffect(() => {
    void api.customers.list().then((result) => setCustomers(result.data || [])).catch(() => setCustomers([]));
    void api.organizations.current().then((result) => {
      const data = result.data || {};
      const supported = [...(data.supported_currencies || []), data.primary_currency].filter(Boolean).map((code: string) => code.toUpperCase());
      const list = supported.length ? [...new Set(supported)] : ["USD"];
      setCurrencies(list);
      setForm((current) => (current.currency_code ? current : { ...current, currency_code: list[0] }));
    }).catch(() => setCurrencies(["USD"]));
  }, []);

  const categoryFields = useMemo(() => {
    switch (form.category) {
      case "vehicle": return [["registration_number", "Registration number"], ["chassis_number", "Chassis number"], ["make", "Make"], ["model", "Model"], ["year", "Year"]];
      case "real_estate": return [["title_deed_number", "Title deed number"], ["property_type", "Property type"], ["location", "Property location"]];
      case "machinery": return [["serial_number", "Serial number"], ["manufacturer", "Manufacturer"]];
      default: return [];
    }
  }, [form.category]);

  const setField = (key: string, value: string) => setForm((current) => ({ ...current, [key]: value }));

  const submitAsset = async (event: React.FormEvent) => {
    event.preventDefault();
    setSaving(true);
    try {
      const attributes: Record<string, string> = {};
      categoryFields.forEach(([key]) => {
        if (form[key]) attributes[key] = form[key];
      });
      await api.collaterals.create({
        branch_id: form.branch_id || undefined,
        customer_id: form.customer_id,
        category: form.category,
        name: form.name,
        owner_name: form.owner_name || undefined,
        estimated_value: form.estimated_value || undefined,
        currency_code: form.currency_code || currencies[0],
        attributes: Object.keys(attributes).length ? attributes : undefined,
      });
      setRegisterOpen(false);
      setForm({});
      await refresh();
      toast.success("Collateral asset registered as draft.");
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Could not register the asset.");
    } finally {
      setSaving(false);
    }
  };

  const submitReview = async (event: React.FormEvent) => {
    event.preventDefault();
    if (!reviewTarget) return;
    try {
      await api.collaterals.review(reviewTarget.id, { status: reviewStatus, review_notes: reviewNotes || undefined });
      setReviewTarget(null);
      setReviewNotes("");
      await refresh();
      toast.success("Verification decision recorded.");
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Could not record the decision.");
    }
  };

  if (error && !assets.length && !summary) {
    return <div className="p-5 sm:p-6"><ErrorState title="Collateral data unavailable" message={error} errorCode="COLLATERAL_API_UNAVAILABLE" onRetry={() => void refresh()} showFallbackToDemo={false} /></div>;
  }

  const totalValue = summary?.totalValueByCurrency?.length === 1
    ? `${summary.totalValueByCurrency[0].currencyCode} ${summary.totalValueByCurrency[0].amount}`
    : summary?.totalValueByCurrency?.length
      ? `${summary.totalValueByCurrency.length} currencies`
      : "—";

  return (
    <div className="space-y-5 p-4 sm:p-6">
      <header className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <h1 className="text-2xl font-extrabold text-slate-900 dark:text-white">Collateral Management</h1>
          <p className="mt-1 max-w-2xl text-sm leading-6 text-slate-600 dark:text-slate-300">Register assets, verify ownership, record valuations, pledge collateral to financing and manage release.</p>
        </div>
        <Button className="bg-[#D2F55C] text-[#0C0D19] hover:bg-[#C6E643]" onClick={() => setRegisterOpen(true)}><Plus className="mr-1 h-4 w-4" /> Register Asset</Button>
      </header>

      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        {loading && !summary ? <>{[0, 1, 2, 3].map((key) => <Skeleton key={key} className="h-32 rounded-xl" />)}</> : <>
          <StatCard title="Total Assets" value={summary?.totalAssets ?? "—"} subtitle="Registered collateral records" />
          <StatCard title="Pledged" value={summary?.pledgedAssets ?? "—"} subtitle={`${summary?.activePledges ?? 0} active pledges`} />
          <StatCard title="Pending Verification" value={summary?.pendingVerification ?? "—"} subtitle="Awaiting ownership check" />
          <StatCard title="Assessed Value" value={totalValue} subtitle={summary?.ltvPolicyConfigured ? `LTV limit ${summary.maxLtvPercent}%` : "LTV policy not configured"} />
        </>}
      </div>

      {error && <div role="status" className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">{error}</div>}

      <Card className="rounded-2xl">
        <CardHeader className="gap-4">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <CardTitle className="flex items-center gap-2 text-base"><Vault className="h-4 w-4 text-[#6D6E75]" /> Collateral Register</CardTitle>
            <label className="relative w-full sm:max-w-sm"><span className="sr-only">Search by name, owner or reference</span><Search aria-hidden="true" className="absolute left-3 top-3 h-4 w-4 text-slate-400" /><Input className="h-10 pl-9" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Search name, owner or reference" /></label>
          </div>
          <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-5">
            {user?.role === "admin" && <label className="text-xs font-medium text-slate-600">Branch<select aria-label="Filter by branch" value={branchId} onChange={(event) => setBranchId(event.target.value)} className="mt-1 h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900"><option value="">All branches</option>{branches.map((branch) => <option key={branch.id} value={branch.id}>{branch.name}</option>)}</select></label>}
            <label className="text-xs font-medium text-slate-600">Status<select aria-label="Filter by status" value={status} onChange={(event) => setStatus(event.target.value)} className="mt-1 h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900"><option value="">All statuses</option>{STATUSES.map((value) => <option key={value} value={value}>{statusLabel(value)}</option>)}</select></label>
            <label className="text-xs font-medium text-slate-600">Category<select aria-label="Filter by category" value={category} onChange={(event) => setCategory(event.target.value)} className="mt-1 h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900"><option value="">All categories</option>{CATEGORIES.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}</select></label>
          </div>
        </CardHeader>
        <CardContent>
          {loading && !assets.length ? <div className="space-y-2">{[0, 1, 2].map((key) => <Skeleton key={key} className="h-14 rounded-lg" />)}</div> : assets.length ? <>
            <div className="hidden overflow-x-auto md:block">
              <table className="w-full min-w-[980px] text-left text-sm">
                <thead className="border-b border-slate-100 text-xs text-slate-500 dark:border-slate-800"><tr>{["Reference", "Asset", "Customer", "Category", "Estimated value", "Assessed value", "Status", "Pledges", "Branch", "Actions"].map((heading) => <th key={heading} className="px-3 py-3 font-semibold">{heading}</th>)}</tr></thead>
                <tbody className="divide-y divide-slate-100 dark:divide-slate-800">{assets.map((asset) => <tr key={asset.id} className="hover:bg-slate-50/70 dark:hover:bg-slate-800/30">
                  <td className="px-3 py-3 font-mono text-xs">{asset.reference}</td>
                  <td className="px-3 py-3"><button className="text-left font-semibold hover:underline" onClick={() => navigate(profilePath(asset.id))}>{asset.name}</button><p className="text-xs text-slate-500">{asset.ownerName || "—"}</p></td>
                  <td className="px-3 py-3">{asset.customer?.name || "—"}</td>
                  <td className="px-3 py-3 capitalize">{asset.category.replace("_", " ")}</td>
                  <td className="px-3 py-3">{money(asset.estimatedValue, asset.currencyCode)}</td>
                  <td className="px-3 py-3">{money(asset.assessedValue, asset.currencyCode)}</td>
                  <td className="px-3 py-3"><Badge className={`capitalize ${statusClass(asset.status)}`}>{statusLabel(asset.status)}</Badge></td>
                  <td className="px-3 py-3">{asset.activePledgesCount ?? 0}</td>
                  <td className="px-3 py-3">{branches.find((branch) => String(branch.id) === asset.branchId)?.name || "—"}</td>
                  <td className="px-3 py-3"><div className="flex gap-1">
                    <Button variant="ghost" size="icon" aria-label={`View ${asset.name}`} onClick={() => navigate(profilePath(asset.id))}><Eye className="h-4 w-4" /></Button>
                    {asset.status === "pending_verification" && canReviewRole(user?.role) && <Button variant="outline" size="sm" onClick={() => { setReviewTarget(asset); setReviewStatus("available"); }}>Review</Button>}
                  </div></td>
                </tr>)}</tbody>
              </table>
            </div>
            <div className="space-y-3 md:hidden">{assets.map((asset) => <article key={asset.id} className="rounded-xl border border-slate-200 p-4 dark:border-slate-700">
              <div className="flex items-start justify-between gap-3"><div className="min-w-0"><p className="font-semibold">{asset.name}</p><p className="font-mono text-xs text-slate-500">{asset.reference}</p></div><Badge className={`shrink-0 capitalize ${statusClass(asset.status)}`}>{statusLabel(asset.status)}</Badge></div>
              <p className="mt-3 text-sm text-slate-600 dark:text-slate-300">{asset.customer?.name || "—"} · {asset.category.replace("_", " ")}</p>
              <div className="mt-3 flex flex-wrap justify-between gap-2 text-xs text-slate-500"><span>Assessed: {money(asset.assessedValue, asset.currencyCode)}</span><span>{asset.activePledgesCount ?? 0} active pledge(s)</span></div>
              <div className="mt-3 flex gap-2"><Button variant="outline" size="sm" onClick={() => navigate(profilePath(asset.id))}>View asset</Button>{asset.status === "pending_verification" && canReviewRole(user?.role) && <Button size="sm" onClick={() => { setReviewTarget(asset); setReviewStatus("available"); }}>Review</Button>}</div>
            </article>)}</div>
            <div className="mt-4 flex items-center justify-between gap-3 text-sm text-slate-500"><span>Page {page} of {lastPage}</span><div className="flex gap-2"><Button size="sm" variant="outline" disabled={page <= 1 || loading} onClick={() => setPage((current) => current - 1)}>Previous</Button><Button size="sm" variant="outline" disabled={page >= lastPage || loading} onClick={() => setPage((current) => current + 1)}>Next</Button></div></div>
          </> : <EmptyState title="No collateral assets" description="Search filters may be limiting the results, or no assets have been registered yet." variant="general" actionText="Register Asset" onAction={() => setRegisterOpen(true)} />}
        </CardContent>
      </Card>

      <Dialog open={registerOpen} onOpenChange={setRegisterOpen}>
        <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
          <DialogHeader><DialogTitle>Register Collateral Asset</DialogTitle><DialogDescription>The asset is saved as a draft until documents are uploaded and verification is submitted.</DialogDescription></DialogHeader>
          <form onSubmit={submitAsset} className="grid gap-4 sm:grid-cols-2">
            <label className="text-xs font-medium text-slate-600 sm:col-span-2">Customer<select required value={form.customer_id || ""} onChange={(event) => setField("customer_id", event.target.value)} className="mt-1 h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900"><option value="">Select customer</option>{customers.map((customer) => <option key={customer.id} value={customer.id}>{customer.name} ({customer.customer_code || customer.id})</option>)}</select></label>
            <label className="text-xs font-medium text-slate-600">Branch{user?.role === "admin" && <select required value={form.branch_id || ""} onChange={(event) => setField("branch_id", event.target.value)} className="mt-1 h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900"><option value="">Select branch</option>{branches.map((branch) => <option key={branch.id} value={branch.id}>{branch.name}</option>)}</select>}</label>
            <label className="text-xs font-medium text-slate-600">Category<select required value={form.category || ""} onChange={(event) => setField("category", event.target.value)} className="mt-1 h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900"><option value="">Select category</option>{CATEGORIES.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}</select></label>
            <label className="text-xs font-medium text-slate-600 sm:col-span-2">Asset name<input required minLength={3} value={form.name || ""} onChange={(event) => setField("name", event.target.value)} className="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm dark:border-slate-700 dark:bg-slate-900" placeholder="e.g. Toyota Hilux 2019" /></label>
            <label className="text-xs font-medium text-slate-600">Owner name<input value={form.owner_name || ""} onChange={(event) => setField("owner_name", event.target.value)} className="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
            <label className="text-xs font-medium text-slate-600">Estimated value<input required type="number" min="0" step="0.01" value={form.estimated_value || ""} onChange={(event) => setField("estimated_value", event.target.value)} className="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
            <label className="text-xs font-medium text-slate-600">Currency<select required value={form.currency_code || currencies[0]} onChange={(event) => setField("currency_code", event.target.value)} className="mt-1 h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900">{currencies.map((code) => <option key={code} value={code}>{code}</option>)}</select></label>
            {categoryFields.map(([key, label]) => <label key={key} className="text-xs font-medium text-slate-600">{label}<input value={form[key] || ""} onChange={(event) => setField(key, event.target.value)} className="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>)}
            <DialogFooter className="sm:col-span-2"><Button type="button" variant="outline" onClick={() => setRegisterOpen(false)}>Cancel</Button><Button type="submit" disabled={saving} className="bg-[#D2F55C] text-[#0C0D19] hover:bg-[#C6E643]">{saving ? "Saving…" : "Save draft"}</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={Boolean(reviewTarget)} onOpenChange={(open) => { if (!open) setReviewTarget(null); }}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader><DialogTitle>Verify {reviewTarget?.name}</DialogTitle><DialogDescription>Ownership and asset checks must be completed before the asset becomes available for pledging. You cannot verify an asset you submitted.</DialogDescription></DialogHeader>
          <form onSubmit={submitReview} className="space-y-4">
            <label className="text-xs font-medium text-slate-600">Decision<select value={reviewStatus} onChange={(event) => setReviewStatus(event.target.value)} className="mt-1 h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900"><option value="available">Verified — mark available</option><option value="under_review">Return for more information</option><option value="rejected">Reject asset</option></select></label>
            <label className="text-xs font-medium text-slate-600">Notes<textarea value={reviewNotes} onChange={(event) => setReviewNotes(event.target.value)} rows={3} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
            <DialogFooter><Button type="button" variant="outline" onClick={() => setReviewTarget(null)}>Cancel</Button><Button type="submit">Record decision</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
};
