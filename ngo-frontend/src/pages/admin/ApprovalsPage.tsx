import React, { useCallback, useEffect, useState } from "react";
import { useNavigate } from "react-router-dom";
import { api } from "@/lib/api";
import type { FinancingApplication } from "@/types/financing";
import { useAuthStore, useBranchStore } from "@/store";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { StatCard } from "@/components/ui/stat-card";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { EmptyState, Skeleton } from "@/components/ui/empty-state";
import { ErrorState } from "@/components/ui/error-state";
import { toast } from "@/components/ui/toast-system";
import { BadgeCheck, Eye } from "@/lib/icons";

const statusClass = (status: string) => {
  if (["submitted", "resubmitted", "under_review"].includes(status)) return "bg-indigo-100 text-indigo-900";
  return "bg-slate-100 text-slate-700";
};
const statusLabel = (status: string) => status.replaceAll("_", " ");
const productLabel = (product: string) => product.charAt(0).toUpperCase() + product.slice(1);
const money = (value: string, currency: string) => `${currency} ${value}`;

export const ApprovalsPage: React.FC = () => {
  const navigate = useNavigate();
  const user = useAuthStore((state) => state.user);
  const branches = useBranchStore((state) => state.branches);
  const [applications, setApplications] = useState<FinancingApplication[]>([]);
  const [queueFilter, setQueueFilter] = useState<"submitted" | "under_review" | "all">("submitted");
  const [branchId, setBranchId] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [decision, setDecision] = useState<{ application: FinancingApplication; action: string; title: string; notesRequired: boolean } | null>(null);
  const [notes, setNotes] = useState("");
  const [busy, setBusy] = useState(false);
  const [counts, setCounts] = useState({ awaiting: 0, review: 0 });

  const refresh = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const [summary, result] = await Promise.all([
        api.financingApplications.summary(),
        api.financingApplications.list({
          // "submitted" tab covers submitted + resubmitted; API takes a single status so fetch open items and filter client-side.
          status: queueFilter === "under_review" ? "under_review" : undefined,
          branch_id: branchId || undefined,
          per_page: 50,
        }),
      ]);
      const allowed = queueFilter === "all"
        ? ["submitted", "resubmitted", "under_review"]
        : queueFilter === "submitted"
          ? ["submitted", "resubmitted"]
          : ["under_review"];
      setApplications((result.data || []).filter((a) => allowed.includes(a.status)));
      setCounts({ awaiting: summary.data?.awaitingApproval ?? 0, review: summary.data?.underReview ?? 0 });
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Approval queue unavailable.");
    } finally {
      setLoading(false);
    }
  }, [queueFilter, branchId]);

  useEffect(() => { void refresh(); }, [refresh]);

  const runDecision = async () => {
    if (!decision) return;
    setBusy(true);
    try {
      await api.financingApplications.decide(decision.application.id, { action: decision.action, notes: notes || undefined });
      toast.success("Decision recorded.");
      setDecision(null);
      setNotes("");
      await refresh();
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Could not record the decision.");
    } finally {
      setBusy(false);
    }
  };

  const openDecision = (application: FinancingApplication, action: string) => {
    const meta: Record<string, { title: string; notesRequired: boolean }> = {
      start_review: { title: "Start review", notesRequired: false },
      approve: { title: "Approve application", notesRequired: false },
      return: { title: "Return for correction", notesRequired: true },
      reject: { title: "Reject application", notesRequired: true },
    };
    setNotes("");
    setDecision({ application, action, ...meta[action] });
  };

  if (error && !applications.length) {
    return <div className="p-5 sm:p-6"><ErrorState title="Approval queue unavailable" message={error} errorCode="APPROVALS_API_UNAVAILABLE" onRetry={() => void refresh()} showFallbackToDemo={false} /></div>;
  }

  return (
    <div className="space-y-5 p-4 sm:p-6">
      <header>
        <h1 className="text-2xl font-extrabold text-slate-900 dark:text-white">Approvals</h1>
        <p className="mt-1 max-w-2xl text-sm leading-6 text-slate-600 dark:text-slate-300">Central maker-checker queue for financing applications. Decisions never execute contracts or post financial transactions automatically.</p>
      </header>

      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        {loading ? <>{[0, 1].map((k) => <Skeleton key={k} className="h-32 rounded-xl" />)}</> : <>
          <StatCard title="Awaiting Approval" value={counts.awaiting} subtitle="Submitted and resubmitted" />
          <StatCard title="Under Review" value={counts.review} subtitle="With a reviewer" />
          <StatCard title="In Queue" value={applications.length} subtitle="Matching current filter" />
        </>}
      </div>

      <Card className="rounded-2xl">
        <CardHeader className="gap-4">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <CardTitle className="flex items-center gap-2 text-base"><BadgeCheck className="h-4 w-4 text-[#6D6E75]" /> Review Queue</CardTitle>
            <div className="flex flex-wrap gap-2">
              {(["submitted", "under_review", "all"] as const).map((value) => (
                <Button key={value} size="sm" variant={queueFilter === value ? "default" : "outline"} onClick={() => setQueueFilter(value)} className={queueFilter === value ? "bg-[#0C0D19] text-white" : ""}>{value === "all" ? "All open" : value === "submitted" ? "Awaiting" : "Under review"}</Button>
              ))}
              {user?.role === "admin" && <select aria-label="Filter by branch" value={branchId} onChange={(e) => setBranchId(e.target.value)} className="h-9 rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900"><option value="">All branches</option>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</select>}
            </div>
          </div>
        </CardHeader>
        <CardContent>
          {loading && !applications.length ? <div className="space-y-2">{[0, 1, 2].map((k) => <Skeleton key={k} className="h-14 rounded-lg" />)}</div> : applications.length ? <div className="space-y-3">
            {applications.map((application) => <article key={application.id} className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 p-4 dark:border-slate-700">
              <div className="min-w-0">
                <div className="flex flex-wrap items-center gap-2"><button className="font-mono text-xs font-semibold hover:underline" onClick={() => navigate(`/admin/financing-applications/${application.id}`)}>{application.reference}</button><Badge className={`capitalize ${statusClass(application.status)}`}>{statusLabel(application.status)}</Badge><Badge variant="outline" className="capitalize">{productLabel(application.product)}</Badge></div>
                <p className="mt-1 text-sm font-medium">{application.customer?.name} · {money(application.requestedAmount, application.currencyCode)}</p>
                <p className="mt-0.5 text-xs text-slate-500">{application.branch?.name || ""} · {application.customerType} · submitted {application.submittedAt ? new Date(application.submittedAt).toLocaleDateString() : "—"}{application.submitter?.name ? ` by ${application.submitter.name}` : ""}</p>
              </div>
              <div className="flex flex-wrap gap-2">
                <Button variant="outline" size="sm" onClick={() => navigate(`/admin/financing-applications/${application.id}`)}><Eye className="mr-1 h-4 w-4" /> View</Button>
                {["submitted", "resubmitted"].includes(application.status) && <Button size="sm" onClick={() => openDecision(application, "start_review")}>Start review</Button>}
                {application.status === "under_review" && <>
                  <Button size="sm" onClick={() => openDecision(application, "approve")}>Approve</Button>
                  <Button size="sm" variant="outline" onClick={() => openDecision(application, "return")}>Return</Button>
                  <Button size="sm" variant="outline" className="text-rose-600" onClick={() => openDecision(application, "reject")}>Reject</Button>
                </>}
              </div>
            </article>)}
          </div> : <EmptyState title="Queue is clear" description="No financing applications are waiting for review." variant="general" />}
        </CardContent>
      </Card>

      <Dialog open={!!decision} onOpenChange={(open) => { if (!open) setDecision(null); }}>
        <DialogContent>
          <DialogHeader><DialogTitle>{decision?.title}</DialogTitle><DialogDescription>{decision?.application.reference} — {decision?.application.customer?.name}. {decision?.action === "approve" ? "Approving records the decision only; it does not create a contract or post financial transactions." : "This decision is recorded in the application audit trail."}</DialogDescription></DialogHeader>
          <label className="text-xs font-medium text-slate-600">Notes{decision?.notesRequired ? " (required)" : " (optional)"}<textarea rows={3} value={notes} onChange={(e) => setNotes(e.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
          <DialogFooter>
            <Button variant="outline" onClick={() => setDecision(null)}>Cancel</Button>
            <Button disabled={busy || (decision?.notesRequired && !notes.trim())} onClick={() => void runDecision()}>Confirm</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
};
