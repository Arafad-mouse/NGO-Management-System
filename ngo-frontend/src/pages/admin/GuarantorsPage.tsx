import React, { useCallback, useEffect, useState } from "react";
import { useNavigate } from "react-router-dom";
import { api } from "@/lib/api";
import type { GuaranteeCommitment, GuarantorProfile, GuarantorSummary } from "@/types/guarantor";
import { useAuthStore, useBranchStore } from "@/store";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { StatCard } from "@/components/ui/stat-card";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Badge } from "@/components/ui/badge";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { EmptyState, Skeleton } from "@/components/ui/empty-state";
import { ErrorState } from "@/components/ui/error-state";
import { toast } from "@/components/ui/toast-system";
import { Search, Plus, UserShield, Eye, FileCheck2 } from "@/lib/icons";
import { GuarantorRegistrationWizard } from "@/components/guarantor/GuarantorRegistrationWizard";
import { GuaranteeAssignmentDialog } from "@/components/guarantor/GuaranteeAssignmentDialog";

const formatExposure = (rows?: Array<{ currencyCode: string; amount: string }>) =>
  rows?.length
    ? rows.map((row) => `${row.currencyCode} ${row.amount}`).join(" · ")
    : "—";

const statusClass = (status: string) => {
  if (["verified", "approved", "active"].includes(status)) return "bg-[#EBF9BB] text-[#0C0D19]";
  if (["pending_verification", "pending_approval", "requires_additional_information"].includes(status)) return "bg-amber-100 text-amber-900";
  if (["rejected", "under_dispute"].includes(status)) return "bg-rose-100 text-rose-800";
  return "bg-slate-100 text-slate-700";
};

const statusLabel = (status: string) => status.replaceAll("_", " ");
const canReviewRole = (role?: string) => ["admin", "manager"].includes(String(role));

export const GuarantorsPage: React.FC = () => {
  const navigate = useNavigate();
  const user = useAuthStore((state) => state.user);
  const branches = useBranchStore((state) => state.branches);
  const [profiles, setProfiles] = useState<GuarantorProfile[]>([]);
  const [guarantees, setGuarantees] = useState<GuaranteeCommitment[]>([]);
  const [summary, setSummary] = useState<GuarantorSummary | null>(null);
  const [search, setSearch] = useState("");
  const [branchId, setBranchId] = useState("");
  const [verificationStatus, setVerificationStatus] = useState("");
  const [guaranteeStatus, setGuaranteeStatus] = useState("");
  const [dateFrom, setDateFrom] = useState("");
  const [dateTo, setDateTo] = useState("");
  const [directoryPage, setDirectoryPage] = useState(1);
  const [directoryLastPage, setDirectoryLastPage] = useState(1);
  const [guaranteePage, setGuaranteePage] = useState(1);
  const [guaranteeLastPage, setGuaranteeLastPage] = useState(1);
  const [sortBy, setSortBy] = useState<"name" | "reference">("name");
  const [tab, setTab] = useState("directory");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [wizardOpen, setWizardOpen] = useState(false);
  const [editing, setEditing] = useState<GuarantorProfile | null>(null);
  const [assignmentOpen, setAssignmentOpen] = useState(false);
  const [decisionTarget, setDecisionTarget] = useState<GuaranteeCommitment | null>(null);
  const [decisionKind, setDecisionKind] = useState<"approve" | "release" | "dispute">("approve");
  const [decision, setDecision] = useState("approved");
  const [decisionAmount, setDecisionAmount] = useState("");
  const [decisionReason, setDecisionReason] = useState("");
  const [decisionNotes, setDecisionNotes] = useState("");
  const [decisionEvidence, setDecisionEvidence] = useState<File | undefined>();
  const [decisionBusy, setDecisionBusy] = useState(false);
  const [reviewTarget, setReviewTarget] = useState<GuarantorProfile | null>(null);
  const [reviewStatus, setReviewStatus] = useState("verified");
  const [reviewNotes, setReviewNotes] = useState("");
  const [policyCurrency, setPolicyCurrency] = useState("USD");
  const [policyLimit, setPolicyLimit] = useState("");
  const [policyBusy, setPolicyBusy] = useState(false);
  const profilePath = (id: string) => `${user?.role === "staff" ? "/staff" : "/admin"}/guarantors/${id}`;

  const refresh = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const [directory, stats, commitments] = await Promise.all([
        api.guarantors.list({
          search: search || undefined,
          branch_id: branchId || undefined,
          status: verificationStatus || undefined,
          date_from: dateFrom || undefined,
          date_to: dateTo || undefined,
          per_page: 25,
          page: directoryPage,
        }),
        api.guarantors.summary(),
        api.guarantees.list({
          search: search || undefined,
          status: guaranteeStatus || undefined,
          date_from: dateFrom || undefined,
          date_to: dateTo || undefined,
          per_page: 25,
          page: guaranteePage,
        }),
      ]);
      setProfiles(directory.data || []);
      setDirectoryLastPage(directory.meta?.lastPage || 1);
      setGuaranteeLastPage(commitments.meta?.lastPage || 1);
      setSummary(stats.data || null);
      setGuarantees(commitments.data || []);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Guarantor services are unavailable.");
    } finally {
      setLoading(false);
    }
  }, [search, branchId, verificationStatus, guaranteeStatus, dateFrom, dateTo, directoryPage, guaranteePage]);

  useEffect(() => {
    const timeout = window.setTimeout(() => void refresh(), search ? 250 : 0);
    return () => window.clearTimeout(timeout);
  }, [refresh, search]);

  useEffect(() => {
    setDirectoryPage(1);
    setGuaranteePage(1);
  }, [search, branchId, verificationStatus, guaranteeStatus, dateFrom, dateTo]);

  const openEdit = async (profile: GuarantorProfile) => {
    try {
      const result = await api.guarantors.get(profile.id);
      setEditing(result.data);
      setWizardOpen(true);
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Could not load this profile.");
    }
  };

  const reviewProfile = async () => {
    if (!reviewTarget) return;
    try {
      await api.guarantors.review(reviewTarget.id, { status: reviewStatus, review_notes: reviewNotes });
      setReviewTarget(null);
      setReviewNotes("");
      await refresh();
      toast.success("Verification decision recorded.");
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Could not review the profile.");
    }
  };

  const submitDecision = async (event: React.FormEvent) => {
    event.preventDefault();
    if (!decisionTarget) return;
    setDecisionBusy(true);
    try {
      if (decisionKind === "approve") {
        await api.guarantees.approve(decisionTarget.id, {
          decision,
          approved_amount: decision === "approved" ? decisionAmount : null,
          notes: decisionNotes,
        });
      } else {
        if (decisionKind === "release") {
          await api.guarantees.release(decisionTarget.id, { reason: decisionReason }, decisionEvidence);
        } else {
          await api.guarantees.dispute(decisionTarget.id, { reason: decisionReason });
        }
      }
      setDecisionTarget(null);
      setDecisionEvidence(undefined);
      await refresh();
      toast.success(decisionKind === "approve" ? "Guarantee decision recorded." : decisionKind === "release" ? "Guarantee release recorded." : "Dispute recorded.");
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Could not complete this guarantee action.");
    } finally {
      setDecisionBusy(false);
    }
  };

  const activate = async (item: GuaranteeCommitment) => {
    try {
      await api.guarantees.activate(item.id);
      await refresh();
      toast.success("Guarantee activated.");
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Could not activate the guarantee.");
    }
  };

  const saveExposurePolicy = async (event: React.FormEvent) => {
    event.preventDefault();
    setPolicyBusy(true);
    try {
      const limits = Object.fromEntries((summary?.guaranteeExposureLimits || []).map((item) => [item.currencyCode, item.amount]));
      limits[policyCurrency.toUpperCase()] = policyLimit;
      await api.organizations.updateGuaranteePolicy(limits);
      setPolicyLimit("");
      await refresh();
      toast.success("Exposure policy saved.");
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Could not save the exposure policy.");
    } finally {
      setPolicyBusy(false);
    }
  };

  const exposure = summary?.activeExposureByCurrency?.length === 1
    ? formatExposure(summary.activeExposureByCurrency)
    : summary?.activeExposureByCurrency?.length
      ? `${summary.activeExposureByCurrency.length} currencies`
      : "—";
  const reviewable = canReviewRole(user?.role);
  const sortedProfiles = [...profiles].sort((a, b) => sortBy === "name"
    ? a.fullName.localeCompare(b.fullName)
    : a.reference.localeCompare(b.reference));

  if (error && !profiles.length && !summary) {
    return <div className="p-5 sm:p-6"><ErrorState title="Guarantor data unavailable" message={error} errorCode="GUARANTOR_API_UNAVAILABLE" onRetry={() => void refresh()} showFallbackToDemo={false} /></div>;
  }

  return (
    <div className="space-y-5 p-4 sm:p-6">
      <header className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <h1 className="text-2xl font-extrabold text-slate-900 dark:text-white">Guarantor Management</h1>
          <p className="mt-1 max-w-2xl text-sm leading-6 text-slate-600 dark:text-slate-300">Manage guarantor profiles, verification, guarantee commitments and financial exposure.</p>
        </div>
        <div className="flex flex-wrap gap-2">
          <Button variant="outline" onClick={() => setAssignmentOpen(true)}><FileCheck2 className="mr-2 h-4 w-4" /> Assign Guarantor</Button>
          <Button className="bg-[#D2F55C] text-[#0C0D19] hover:bg-[#C6E643]" onClick={() => { setEditing(null); setWizardOpen(true); }}><Plus className="mr-1 h-4 w-4" /> Register Guarantor</Button>
        </div>
      </header>

      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        {loading && !summary ? <>{[0, 1, 2, 3].map((key) => <Skeleton key={key} className="h-32 rounded-xl" />)}</> : <>
          <StatCard title="Total Guarantors" value={summary?.registeredProfiles ?? "—"} subtitle="Registered profiles" />
          <StatCard title="Active Guarantees" value={summary?.activeGuarantees ?? "—"} subtitle="Approved and active" />
          <StatCard title="Pending Verification" value={summary?.pendingVerification ?? "—"} subtitle="Awaiting review" />
          <StatCard title="Active Exposure" value={exposure} subtitle={(summary?.activeExposureByCurrency?.length ?? 0) > 1 ? "See currency breakdown" : summary?.capacityPolicyConfigured ? undefined : "Capacity policy not configured"} />
        </>}
      </div>

      {error && <div role="status" className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">{error}</div>}

      <Tabs value={tab} onValueChange={setTab}>
        <TabsList className="max-w-full overflow-x-auto">
          <TabsTrigger value="directory">Directory</TabsTrigger>
          <TabsTrigger value="guarantees">Guarantees</TabsTrigger>
          <TabsTrigger value="verification">Verification</TabsTrigger>
          <TabsTrigger value="exposure">Exposure</TabsTrigger>
        </TabsList>

        <TabsContent value="directory">
          <Card className="rounded-2xl">
            <CardHeader className="gap-4">
              <div className="flex flex-wrap items-center justify-between gap-3">
                <CardTitle className="flex items-center gap-2 text-base"><UserShield className="h-4 w-4 text-[#6D6E75]" /> Guarantor Directory</CardTitle>
                <label className="relative w-full sm:max-w-sm"><span className="sr-only">Search by name, phone, or reference</span><Search aria-hidden="true" className="absolute left-3 top-3 h-4 w-4 text-slate-400" /><Input className="h-10 pl-9" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Search name, phone or reference" /></label>
              </div>
              <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-5">
                {user?.role === "admin" && <label className="text-xs font-medium text-slate-600">Branch<select aria-label="Filter by branch" value={branchId} onChange={(event) => setBranchId(event.target.value)} className="mt-1 h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900"><option value="">All branches</option>{branches.map((branch) => <option key={branch.id} value={branch.id}>{branch.name}</option>)}</select></label>}
                <label className="text-xs font-medium text-slate-600">Verification status<select aria-label="Filter by verification status" value={verificationStatus} onChange={(event) => setVerificationStatus(event.target.value)} className="mt-1 h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900"><option value="">All statuses</option>{["draft", "pending_verification", "verified", "requires_additional_information", "rejected", "inactive"].map((value) => <option key={value} value={value}>{statusLabel(value)}</option>)}</select></label>
                <label className="text-xs font-medium text-slate-600">Guarantee status<select aria-label="Filter by guarantee status" value={guaranteeStatus} onChange={(event) => setGuaranteeStatus(event.target.value)} className="mt-1 h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900"><option value="">All guarantees</option>{["pending_approval", "approved", "active", "released", "expired", "rejected", "under_dispute"].map((value) => <option key={value} value={value}>{statusLabel(value)}</option>)}</select></label>
                <label className="text-xs font-medium text-slate-600">Registered from<Input aria-label="Registered from" type="date" className="mt-1" value={dateFrom} onChange={(event) => setDateFrom(event.target.value)} /></label>
                <label className="text-xs font-medium text-slate-600">Registered to<Input aria-label="Registered to" type="date" className="mt-1" value={dateTo} onChange={(event) => setDateTo(event.target.value)} /></label>
                <label className="text-xs font-medium text-slate-600">Sort by<select aria-label="Sort directory" value={sortBy} onChange={(event) => setSortBy(event.target.value as "name" | "reference")} className="mt-1 h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900"><option value="name">Name</option><option value="reference">Reference</option></select></label>
              </div>
            </CardHeader>
            <CardContent>
              {loading && !profiles.length ? <div className="space-y-2">{[0, 1, 2].map((key) => <Skeleton key={key} className="h-14 rounded-lg" />)}</div> : profiles.length ? <>
                <div className="hidden overflow-x-auto md:block">
                  <table className="w-full min-w-[1060px] text-left text-sm">
                    <thead className="border-b border-slate-100 text-xs text-slate-500 dark:border-slate-800"><tr>{["Reference", "Guarantor", "Phone", "Occupation", "Linked customers", "Active guarantees", "Exposure", "KYC status", "Branch", "Actions"].map((heading) => <th key={heading} className="px-3 py-3 font-semibold">{heading}</th>)}</tr></thead>
                    <tbody className="divide-y divide-slate-100 dark:divide-slate-800">{sortedProfiles.map((profile) => <tr key={profile.id} className="hover:bg-slate-50/70 dark:hover:bg-slate-800/30">
                      <td className="px-3 py-3 font-mono text-xs">{profile.reference}</td>
                      <td className="px-3 py-3"><button className="text-left font-semibold hover:underline" onClick={() => navigate(profilePath(profile.id))}>{profile.fullName}</button></td>
                      <td className="px-3 py-3">{profile.phone}</td><td className="px-3 py-3">{profile.occupation || "—"}</td>
                      <td className="px-3 py-3">{profile.linkedCustomers?.length ?? "—"}</td><td className="px-3 py-3">{profile.activeGuaranteesCount ?? 0}</td>
                      <td className="px-3 py-3">{formatExposure(profile.activeExposureByCurrency)}</td>
                      <td className="px-3 py-3"><Badge className={`capitalize ${statusClass(profile.status)}`}>{statusLabel(profile.status)}</Badge></td>
                      <td className="px-3 py-3">{branches.find((branch) => String(branch.id) === profile.branchId)?.name || "—"}</td>
                      <td className="px-3 py-3"><div className="flex gap-1">
                        <Button variant="ghost" size="icon" aria-label={`View ${profile.fullName}`} onClick={() => navigate(profilePath(profile.id))}><Eye className="h-4 w-4" /></Button>
                        {["draft", "requires_additional_information"].includes(profile.status) && <Button variant="outline" size="sm" onClick={() => void openEdit(profile)}>Continue</Button>}
                        {profile.status === "pending_verification" && reviewable && <Button variant="outline" size="sm" onClick={() => { setReviewTarget(profile); setReviewStatus("verified"); }}>Review</Button>}
                      </div></td>
                    </tr>)}</tbody>
                  </table>
                </div>
                <div className="space-y-3 md:hidden">{sortedProfiles.map((profile) => <article key={profile.id} className="rounded-xl border border-slate-200 p-4 dark:border-slate-700">
                  <div className="flex items-start justify-between gap-3"><div className="min-w-0"><p className="font-semibold">{profile.fullName}</p><p className="font-mono text-xs text-slate-500">{profile.reference}</p></div><Badge className={`shrink-0 capitalize ${statusClass(profile.status)}`}>{statusLabel(profile.status)}</Badge></div>
                  <p className="mt-3 text-sm text-slate-600 dark:text-slate-300">{profile.phone} · {profile.occupation || "Occupation not recorded"}</p>
                  <div className="mt-3 flex flex-wrap justify-between gap-2 text-xs text-slate-500"><span>Active guarantees: {profile.activeGuaranteesCount ?? 0}</span><span>{formatExposure(profile.activeExposureByCurrency)}</span></div>
                  <div className="mt-3 flex gap-2"><Button variant="outline" size="sm" onClick={() => navigate(profilePath(profile.id))}>View profile</Button>{profile.status === "pending_verification" && reviewable && <Button size="sm" onClick={() => { setReviewTarget(profile); setReviewStatus("verified"); }}>Review</Button>}</div>
                </article>)}</div>
                <div className="mt-4 flex items-center justify-between gap-3 text-sm text-slate-500"><span>Page {directoryPage} of {directoryLastPage}</span><div className="flex gap-2"><Button size="sm" variant="outline" disabled={directoryPage <= 1 || loading} onClick={() => setDirectoryPage((current) => current - 1)}>Previous</Button><Button size="sm" variant="outline" disabled={directoryPage >= directoryLastPage || loading} onClick={() => setDirectoryPage((current) => current + 1)}>Next</Button></div></div>
              </> : <EmptyState title="No guarantor profiles" description="Search filters may be limiting the results, or no guarantor profiles have been registered yet." variant="general" actionText="Register Guarantor" onAction={() => setWizardOpen(true)} />}
            </CardContent>
          </Card>
        </TabsContent>

        <TabsContent value="guarantees">
          <Card className="rounded-2xl"><CardHeader className="flex flex-row items-center justify-between gap-3"><CardTitle>Guarantee Commitments</CardTitle><Button variant="outline" onClick={() => setAssignmentOpen(true)}><Plus className="mr-2 h-4 w-4" /> Assign guarantor</Button></CardHeader><CardContent>
            {loading && !guarantees.length ? <Skeleton className="h-24 rounded-xl" /> : guarantees.length ? <div className="space-y-3">{guarantees.map((item) => <div key={item.id} className="flex flex-col justify-between gap-3 rounded-xl bg-[#F7F8F6] p-4 sm:flex-row sm:items-center">
              <div className="min-w-0"><p className="font-semibold">{item.reference} · {item.guarantor?.fullName || "Guarantor"}</p><p className="mt-1 text-sm text-slate-600">{item.customer?.name || "Customer"} · {item.contractReference}</p><p className="mt-1 text-xs text-slate-500">{item.relationship} · {item.startDate}{item.expiryDate ? ` — ${item.expiryDate}` : ""}</p></div>
              <div className="flex flex-wrap items-center gap-2 sm:justify-end"><div className="mr-2 text-right"><p className="font-bold tabular-nums">{item.currencyCode} {item.approvedAmount || item.proposedAmount}</p><p className="text-xs text-slate-500">{item.approvedAmount ? "Approved coverage" : "Proposed coverage"}</p></div><Badge className={`capitalize ${statusClass(item.status)}`}>{statusLabel(item.status)}</Badge>
                {reviewable && item.status === "pending_approval" && <Button size="sm" variant="outline" onClick={() => { setDecisionTarget(item); setDecisionKind("approve"); setDecision("approved"); setDecisionAmount(item.proposedAmount); setDecisionNotes(""); }}>Review</Button>}
                {reviewable && item.status === "approved" && <Button size="sm" onClick={() => void activate(item)}>Activate</Button>}
                {reviewable && item.status === "active" && <><Button size="sm" variant="outline" onClick={() => { setDecisionTarget(item); setDecisionKind("dispute"); setDecisionReason(""); }}>Raise dispute</Button><Button size="sm" variant="outline" onClick={() => { setDecisionTarget(item); setDecisionKind("release"); setDecisionReason(""); setDecisionEvidence(undefined); }}>Release</Button></>}
              </div>
            </div>)}</div> : <EmptyState title="No guarantee commitments" description="A guarantor profile does not create liability. Propose a commitment only against an eligible financing contract with separate consent." variant="general" actionText="Assign Guarantor" onAction={() => setAssignmentOpen(true)} />}
            {guarantees.length > 0 && <div className="mt-4 flex items-center justify-between gap-3 text-sm text-slate-500"><span>Page {guaranteePage} of {guaranteeLastPage}</span><div className="flex gap-2"><Button size="sm" variant="outline" disabled={guaranteePage <= 1 || loading} onClick={() => setGuaranteePage((current) => current - 1)}>Previous</Button><Button size="sm" variant="outline" disabled={guaranteePage >= guaranteeLastPage || loading} onClick={() => setGuaranteePage((current) => current + 1)}>Next</Button></div></div>}
          </CardContent></Card>
        </TabsContent>

        <TabsContent value="verification"><Card className="rounded-2xl"><CardHeader><CardTitle>Verification Queue</CardTitle></CardHeader><CardContent className="space-y-3">
          {profiles.filter((profile) => profile.status === "pending_verification").map((profile) => <div key={profile.id} className="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-[#F7F8F6] p-4"><div><p className="font-semibold">{profile.fullName}</p><p className="text-xs text-slate-500">{profile.reference} · {profile.phone}</p></div><div className="flex gap-2"><Button variant="outline" size="sm" onClick={() => navigate(profilePath(profile.id))}>View</Button>{reviewable && <Button size="sm" onClick={() => { setReviewTarget(profile); setReviewStatus("verified"); }}>Review</Button>}</div></div>)}
          {!profiles.some((profile) => profile.status === "pending_verification") && <p className="py-8 text-center text-sm text-slate-500">No guarantor verification cases are waiting in the current filters.</p>}
        </CardContent></Card></TabsContent>

        <TabsContent value="exposure"><div className="grid gap-4 lg:grid-cols-[1.2fr_0.8fr]"><Card className="rounded-2xl"><CardHeader><CardTitle>Active Exposure by Currency</CardTitle></CardHeader><CardContent className="space-y-3">{summary?.activeExposureByCurrency?.length ? summary.activeExposureByCurrency.map((row) => <div key={row.currencyCode} className="flex justify-between rounded-xl bg-[#F7F8F6] p-4"><span className="text-sm text-slate-600">{row.currencyCode}</span><strong className="tabular-nums">{row.amount}</strong></div>) : <p className="text-sm text-slate-500">No active approved exposure recorded.</p>}</CardContent></Card><Card className="rounded-2xl"><CardHeader><CardTitle>Capacity policy</CardTitle></CardHeader><CardContent className="space-y-4"><p className="text-sm leading-6 text-slate-600">Limits apply per guarantor and currency. Pending and approved commitments reserve capacity; active exposure above shows active commitments only.</p>{summary?.guaranteeExposureLimits?.map((limit) => <div key={limit.currencyCode} className="flex justify-between rounded-lg bg-[#F7F8F6] p-3 text-sm"><span>{limit.currencyCode} limit</span><strong>{limit.amount}</strong></div>)}{user?.role === "admin" && <form onSubmit={(event) => void saveExposurePolicy(event)} className="grid gap-3 sm:grid-cols-2"><label className="space-y-1 text-xs font-medium">Currency code<Input required maxLength={3} value={policyCurrency} onChange={(event) => setPolicyCurrency(event.target.value.toUpperCase())} /></label><label className="space-y-1 text-xs font-medium">Maximum exposure per guarantor<Input required type="number" min="0.01" step="0.01" value={policyLimit} onChange={(event) => setPolicyLimit(event.target.value)} /></label><Button className="sm:col-span-2" disabled={policyBusy} isLoading={policyBusy}>{summary?.capacityPolicyConfigured ? "Save currency limit" : "Configure exposure limit"}</Button></form>}</CardContent></Card></div></TabsContent>
      </Tabs>

      <GuarantorRegistrationWizard open={wizardOpen} onOpenChange={(open) => { setWizardOpen(open); if (!open) setEditing(null); }} profile={editing} onSaved={() => void refresh()} />
      <GuaranteeAssignmentDialog open={assignmentOpen} onOpenChange={setAssignmentOpen} onSaved={() => void refresh()} />

      <Dialog open={Boolean(reviewTarget)} onOpenChange={(open) => !open && setReviewTarget(null)}>
        <DialogContent><DialogHeader><DialogTitle>Review KYC profile</DialogTitle><DialogDescription>{reviewTarget?.reference} · {reviewTarget?.fullName}</DialogDescription></DialogHeader>
          <label className="block space-y-1.5 text-sm font-medium">Decision<select value={reviewStatus} onChange={(event) => setReviewStatus(event.target.value)} className="h-10 w-full rounded-lg border border-slate-200 bg-white px-3 dark:border-slate-700 dark:bg-slate-900"><option value="verified">Verified</option><option value="requires_additional_information">Return for more information</option><option value="rejected">Rejected</option></select></label>
          <label className="block space-y-1.5 text-sm font-medium">Review notes (optional)<textarea value={reviewNotes} onChange={(event) => setReviewNotes(event.target.value)} rows={3} className="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
          <DialogFooter><Button variant="outline" onClick={() => setReviewTarget(null)}>Cancel</Button><Button onClick={() => void reviewProfile()}>Record Decision</Button></DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={Boolean(decisionTarget)} onOpenChange={(open) => !open && setDecisionTarget(null)}>
        <DialogContent><DialogHeader><DialogTitle>{decisionKind === "approve" ? "Guarantee approval review" : decisionKind === "release" ? "Release guarantee" : "Record guarantee dispute"}</DialogTitle><DialogDescription>{decisionTarget?.reference} · {decisionTarget?.guarantor?.fullName}</DialogDescription></DialogHeader>
          <form onSubmit={submitDecision} className="space-y-4">
            {decisionKind === "approve" ? <>
              <label className="block space-y-1.5 text-sm font-medium">Decision<select value={decision} onChange={(event) => setDecision(event.target.value)} className="h-10 w-full rounded-lg border border-slate-200 bg-white px-3 dark:border-slate-700 dark:bg-slate-900"><option value="approved">Approve</option><option value="rejected">Reject</option></select></label>
              {decision === "approved" && <label className="block space-y-1.5 text-sm font-medium">Approved coverage amount<Input required type="number" min="0.01" max={decisionTarget?.proposedAmount} step="0.01" value={decisionAmount} onChange={(event) => setDecisionAmount(event.target.value)} /></label>}
              <label className="block space-y-1.5 text-sm font-medium">Conditions / notes<textarea value={decisionNotes} onChange={(event) => setDecisionNotes(event.target.value)} rows={3} className="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
            </> : decisionKind === "release" ? <>
              <p className="rounded-xl bg-amber-50 p-3 text-sm text-amber-900">Release requires an authorized decision and completed contractual conditions. The backend remains authoritative.</p>
              <label className="block space-y-1.5 text-sm font-medium">Release reason<textarea required minLength={10} value={decisionReason} onChange={(event) => setDecisionReason(event.target.value)} rows={3} className="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
              <label className="block space-y-1.5 text-sm font-medium">Supporting evidence<Input required type="file" accept=".pdf,.jpg,.jpeg,.png" onChange={(event) => setDecisionEvidence(event.target.files?.[0])} /></label>
            </> : <>
              <label className="block space-y-1.5 text-sm font-medium">Dispute reason<textarea required minLength={10} value={decisionReason} onChange={(event) => setDecisionReason(event.target.value)} rows={3} className="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
            </>}
            <DialogFooter><Button type="button" variant="outline" onClick={() => setDecisionTarget(null)}>Cancel</Button><Button disabled={decisionBusy} isLoading={decisionBusy}>{decisionKind === "approve" ? "Record Review" : "Submit Release"}</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
};
