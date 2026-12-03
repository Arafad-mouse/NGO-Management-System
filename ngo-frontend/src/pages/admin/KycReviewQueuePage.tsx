import React, { useCallback, useEffect, useState } from "react";
import { useNavigate } from "react-router-dom";
import { api } from "@/lib/api";
import { useAuthStore, useBranchStore } from "@/store";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { StatCard } from "@/components/ui/stat-card";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { EmptyState, Skeleton } from "@/components/ui/empty-state";
import { ErrorState } from "@/components/ui/error-state";
import { BadgeCheck, Eye, ShieldCheck } from "@/lib/icons";

interface QueueRow {
  id: number;
  registration_code: string;
  status: string;
  applicant_name: string;
  customer_type: string;
  branch_name?: string;
  staff_name?: string;
  submitted_at?: string;
  updated_at?: string;
}

const statusClass = (status: string) => {
  if (status === "pending_verification") return "bg-indigo-100 text-indigo-900";
  if (status === "verified") return "bg-emerald-100 text-emerald-900";
  if (status === "rejected") return "bg-rose-100 text-rose-900";
  if (status === "requires_additional_information") return "bg-amber-100 text-amber-900";
  return "bg-slate-100 text-slate-700";
};
const statusLabel = (status: string) => status.replaceAll("_", " ");

const tabs = [
  { value: "pending_verification", label: "Awaiting review" },
  { value: "requires_additional_information", label: "Info requested" },
  { value: "verified", label: "Verified" },
  { value: "rejected", label: "Rejected" },
  { value: "", label: "All" },
] as const;

export const KycReviewQueuePage: React.FC = () => {
  const navigate = useNavigate();
  const user = useAuthStore((state) => state.user);
  const branches = useBranchStore((state) => state.branches);
  const [rows, setRows] = useState<QueueRow[]>([]);
  const [status, setStatus] = useState<string>("pending_verification");
  const [branchId, setBranchId] = useState("");
  const [search, setSearch] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const refresh = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const result = await api.customerRegistrations.list({
        status: status || undefined,
        branch_id: branchId || undefined,
        search: search || undefined,
      });
      setRows(result.data || []);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "KYC review queue unavailable.");
    } finally {
      setLoading(false);
    }
  }, [status, branchId, search]);

  useEffect(() => { void refresh(); }, [refresh]);

  if (error && !rows.length) {
    return <div className="p-5 sm:p-6"><ErrorState title="KYC review queue unavailable" message={error} errorCode="KYC_QUEUE_UNAVAILABLE" onRetry={() => void refresh()} showFallbackToDemo={false} /></div>;
  }

  return (
    <div className="space-y-5 p-4 sm:p-6">
      <header>
        <h1 className="text-2xl font-extrabold text-slate-900 dark:text-white">KYC Review</h1>
        <p className="mt-1 max-w-2xl text-sm leading-6 text-slate-600 dark:text-slate-300">
          Verify submitted customer registrations, request missing information, or reject with a mandatory reason. The registering officer cannot review their own case.
        </p>
      </header>

      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        {loading ? <Skeleton className="h-32 rounded-xl" /> : <>
          <StatCard title="In Queue" value={rows.length} subtitle="Matching current filter" />
          <StatCard title="Awaiting Review" value={rows.filter((r) => r.status === "pending_verification").length} subtitle="Submitted registrations" />
        </>}
      </div>

      <Card className="rounded-2xl">
        <CardHeader className="gap-4">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <CardTitle className="flex items-center gap-2 text-base"><BadgeCheck className="h-4 w-4 text-[#6D6E75]" /> Review Queue</CardTitle>
            <div className="flex flex-wrap gap-2">
              {tabs.map((tab) => (
                <Button key={tab.value} size="sm" variant={status === tab.value ? "default" : "outline"} onClick={() => setStatus(tab.value)} className={status === tab.value ? "bg-[#0C0D19] text-white" : ""}>{tab.label}</Button>
              ))}
              {user?.role === "admin" && <select aria-label="Filter by branch" value={branchId} onChange={(e) => setBranchId(e.target.value)} className="h-9 rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900"><option value="">All branches</option>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</select>}
              <input aria-label="Search registrations" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search code or officer" className="h-9 rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900" />
            </div>
          </div>
        </CardHeader>
        <CardContent>
          {loading && !rows.length ? <div className="space-y-2">{[0, 1, 2].map((k) => <Skeleton key={k} className="h-14 rounded-lg" />)}</div> : rows.length ? <div className="space-y-3">
            {rows.map((row) => <article key={row.id} className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 p-4 dark:border-slate-700">
              <div className="min-w-0">
                <div className="flex flex-wrap items-center gap-2">
                  <button className="font-mono text-xs font-semibold hover:underline" onClick={() => navigate(`/admin/kyc-review/${row.id}`)}>{row.registration_code}</button>
                  <Badge className={`capitalize ${statusClass(row.status)}`}>{statusLabel(row.status)}</Badge>
                  <Badge variant="outline" className="capitalize">{row.customer_type}</Badge>
                </div>
                <p className="mt-1 text-sm font-medium">{row.applicant_name || "Unnamed applicant"}</p>
                <p className="mt-0.5 text-xs text-slate-500">
                  {row.branch_name || ""}{row.staff_name ? ` · registered by ${row.staff_name}` : ""}{row.submitted_at ? ` · submitted ${new Date(row.submitted_at).toLocaleDateString()}` : " · draft"}
                </p>
              </div>
              <Button variant="outline" size="sm" onClick={() => navigate(`/admin/kyc-review/${row.id}`)}><Eye className="mr-1 h-4 w-4" /> Review</Button>
            </article>)}
          </div> : <EmptyState title="Queue is clear" description="No registrations match the current filter." variant="general" />}
        </CardContent>
      </Card>

      <p className="flex items-center gap-2 text-xs text-slate-500"><ShieldCheck className="h-4 w-4" /> Review decisions are recorded immutably with reviewer identity and timestamp.</p>
    </div>
  );
};
