import React, { useCallback, useEffect, useRef, useState } from "react";
import { useNavigate, useParams } from "react-router-dom";
import { api } from "@/lib/api";
import type { CollateralAsset, CollateralDocument } from "@/types/collateral";
import { useAuthStore, useBranchStore } from "@/store";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Skeleton } from "@/components/ui/empty-state";
import { ErrorState } from "@/components/ui/error-state";
import { toast } from "@/components/ui/toast-system";
import { ArrowLeft, Upload, FileText } from "@/lib/icons";

const DOCUMENT_TYPES: { value: string; label: string }[] = [
  { value: "ownership_certificate", label: "Ownership certificate" },
  { value: "registration", label: "Registration document" },
  { value: "asset_photo", label: "Asset photograph" },
  { value: "valuation_report", label: "Valuation report" },
  { value: "inspection_report", label: "Inspection report" },
  { value: "insurance", label: "Insurance document" },
  { value: "pledge_agreement", label: "Pledge agreement" },
  { value: "release_certificate", label: "Release certificate" },
  { value: "supporting", label: "Supporting document" },
];

const statusClass = (status: string) => {
  if (["available", "released", "verified"].includes(status)) return "bg-[#EBF9BB] text-[#0C0D19]";
  if (["pending_verification", "pending_review", "under_review"].includes(status)) return "bg-amber-100 text-amber-900";
  if (["pledged"].includes(status)) return "bg-indigo-100 text-indigo-900";
  if (["rejected"].includes(status)) return "bg-rose-100 text-rose-800";
  return "bg-slate-100 text-slate-700";
};

const statusLabel = (status: string) => status.replaceAll("_", " ");
const canReviewRole = (role?: string) => ["admin", "manager"].includes(String(role));
const editableStatuses = ["draft", "under_review"];
const documentAllowed = ["draft", "under_review", "pending_verification", "available"];
const formatMoney = (value: string | null | undefined, currency: string) =>
  value === null || value === undefined ? "—" : `${currency} ${value}`;

export const CollateralProfilePage: React.FC = () => {
  const { id } = useParams<{ id: string }>();
  const navigate = useNavigate();
  const user = useAuthStore((state) => state.user);
  const branches = useBranchStore((state) => state.branches);
  const [asset, setAsset] = useState<CollateralAsset | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [valuationOpen, setValuationOpen] = useState(false);
  const [valuationForm, setValuationForm] = useState<Record<string, string>>({});
  const [pledgeOpen, setPledgeOpen] = useState(false);
  const [loans, setLoans] = useState<any[]>([]);
  const [selectedLoan, setSelectedLoan] = useState("");
  const [releaseTarget, setReleaseTarget] = useState<string | null>(null);
  const [releaseReason, setReleaseReason] = useState("");
  const [releaseEvidence, setReleaseEvidence] = useState<File | undefined>();
  const [docType, setDocType] = useState("ownership_certificate");
  const fileInput = useRef<HTMLInputElement>(null);
  const [busy, setBusy] = useState(false);

  const basePath = user?.role === "staff" ? "/staff" : "/admin";

  const load = useCallback(async () => {
    if (!id) return;
    setLoading(true);
    setError("");
    try {
      const result = await api.collaterals.get(id);
      setAsset(result.data || null);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Could not load this asset.");
    } finally {
      setLoading(false);
    }
  }, [id]);

  useEffect(() => { void load(); }, [load]);

  const run = async (action: () => Promise<unknown>, message: string) => {
    setBusy(true);
    try {
      await action();
      await load();
      toast.success(message);
      return true;
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "The action could not be completed.");
      return false;
    } finally {
      setBusy(false);
    }
  };

  const submitForVerification = () => run(() => api.collaterals.submit(asset!.id), "Asset submitted for verification.");

  const saveValuation = async (event: React.FormEvent) => {
    event.preventDefault();
    if (!asset) return;
    const ok = await run(() => api.collaterals.createValuation(asset.id, {
      currency_code: asset.currencyCode,
      estimated_value: valuationForm.estimated_value || undefined,
      market_value: valuationForm.market_value || undefined,
      assessed_value: valuationForm.assessed_value,
      valuation_date: valuationForm.valuation_date,
      valuator_name: valuationForm.valuator_name || undefined,
      valuator_reference: valuationForm.valuator_reference || undefined,
      notes: valuationForm.notes || undefined,
    }), "Valuation submitted for review.");
    if (ok) {
      setValuationOpen(false);
      setValuationForm({});
    }
  };

  const reviewValuation = (valuationId: string, status: "verified" | "rejected") =>
    run(() => api.collaterals.reviewValuation(asset!.id, valuationId, { status }), `Valuation ${status}.`);

  const uploadDocument = async (file: File) => {
    if (!asset) return;
    await run(() => api.collaterals.uploadDocument(asset.id, docType, file), "Document uploaded.");
    if (fileInput.current) fileInput.current.value = "";
  };

  const openPledge = async () => {
    if (!asset) return;
    setPledgeOpen(true);
    setSelectedLoan("");
    try {
      const [active, overdue] = await Promise.all([
        api.loans.list({ customer_id: asset.customerId, status: "active" }),
        api.loans.list({ customer_id: asset.customerId, status: "overdue" }),
      ]);
      setLoans([...(active.data || []), ...(overdue.data || [])]);
    } catch {
      setLoans([]);
    }
  };

  const submitPledge = async (event: React.FormEvent) => {
    event.preventDefault();
    if (!asset || !selectedLoan) return;
    const ok = await run(() => api.collaterals.pledge(asset.id, selectedLoan), "Asset pledged to financing.");
    if (ok) setPledgeOpen(false);
  };

  const submitRelease = async (event: React.FormEvent) => {
    event.preventDefault();
    if (!asset || !releaseTarget) return;
    const ok = await run(() => api.collaterals.release(asset.id, releaseTarget, { reason: releaseReason }, releaseEvidence), "Collateral released.");
    if (ok) {
      setReleaseTarget(null);
      setReleaseReason("");
      setReleaseEvidence(undefined);
    }
  };

  if (loading) {
    return <div className="space-y-4 p-4 sm:p-6">{[0, 1, 2].map((key) => <Skeleton key={key} className="h-40 rounded-xl" />)}</div>;
  }

  if (error || !asset) {
    return <div className="p-5 sm:p-6"><ErrorState title="Collateral asset unavailable" message={error || "Asset not found."} errorCode="COLLATERAL_ASSET_UNAVAILABLE" onRetry={() => void load()} showFallbackToDemo={false} /></div>;
  }

  const attrs = asset.attributes || {};
  const activePledge = asset.pledges?.find((pledge) => pledge.status === "pledged");
  const latestVerified = asset.valuations?.find((valuation) => valuation.status === "verified");

  return (
    <div className="space-y-5 p-4 sm:p-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <button onClick={() => navigate(`${basePath}/collateral`)} className="mb-2 inline-flex items-center gap-1 text-xs font-medium text-slate-500 hover:text-slate-800"><ArrowLeft className="h-3.5 w-3.5" /> Back to register</button>
          <h1 className="text-2xl font-extrabold text-slate-900 dark:text-white">{asset.name}</h1>
          <p className="mt-1 font-mono text-xs text-slate-500">{asset.reference} · {asset.category.replace("_", " ")}</p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <Badge className={`capitalize ${statusClass(asset.status)}`}>{statusLabel(asset.status)}</Badge>
          {editableStatuses.includes(asset.status) && <Button size="sm" disabled={busy} onClick={() => void submitForVerification()}>Submit for verification</Button>}
          {documentAllowed.includes(asset.status) && <Button size="sm" variant="outline" disabled={busy} onClick={() => fileInput.current?.click()}><Upload className="mr-1 h-4 w-4" /> Upload document</Button>}
          {["draft", "under_review", "pending_verification", "available"].includes(asset.status) && <Button size="sm" variant="outline" disabled={busy} onClick={() => setValuationOpen(true)}>Add valuation</Button>}
          {asset.status === "available" && !activePledge && <Button size="sm" className="bg-[#D2F55C] text-[#0C0D19] hover:bg-[#C6E643]" disabled={busy} onClick={() => void openPledge()}>Pledge to financing</Button>}
        </div>
      </div>
      <input ref={fileInput} type="file" accept=".jpg,.jpeg,.png,.webp,.pdf" className="hidden" onChange={(event) => { const file = event.target.files?.[0]; if (file) void uploadDocument(file); }} />

      <div className="grid gap-4 lg:grid-cols-3">
        <div className="space-y-4 lg:col-span-2">
          <Tabs defaultValue="overview">
            <TabsList className="max-w-full overflow-x-auto">
              <TabsTrigger value="overview">Overview</TabsTrigger>
              <TabsTrigger value="valuations">Valuations</TabsTrigger>
              <TabsTrigger value="documents">Documents</TabsTrigger>
              <TabsTrigger value="pledges">Pledges</TabsTrigger>
              <TabsTrigger value="activity">Activity</TabsTrigger>
            </TabsList>

            <TabsContent value="overview">
              <Card className="rounded-2xl"><CardHeader><CardTitle className="text-base">Asset details</CardTitle></CardHeader><CardContent className="grid gap-3 sm:grid-cols-2">
                {[
                  ["Customer", asset.customer?.name || "—"],
                  ["Owner", asset.ownerName || "—"],
                  ["Estimated value", formatMoney(asset.estimatedValue, asset.currencyCode)],
                  ["Assessed value", formatMoney(asset.assessedValue, asset.currencyCode)],
                  ["Branch", branches.find((branch) => String(branch.id) === asset.branchId)?.name || "—"],
                  ["Latest verified valuation", latestVerified ? `${asset.currencyCode} ${latestVerified.assessedValue} · ${latestVerified.valuationDate}` : "—"],
                ].map(([label, value]) => <div key={label} className="rounded-xl border border-slate-100 px-3 py-2.5 text-xs dark:border-slate-800"><p className="text-slate-500">{label}</p><p className="mt-1 font-semibold text-slate-800 dark:text-slate-200">{value}</p></div>)}
                {Object.keys(attrs).length > 0 && <div className="sm:col-span-2 rounded-xl border border-slate-100 px-3 py-2.5 text-xs dark:border-slate-800"><p className="font-semibold text-slate-800 dark:text-slate-200">Category details</p><dl className="mt-2 grid gap-2 sm:grid-cols-2">{Object.entries(attrs).filter(([, value]) => value).map(([key, value]) => <div key={key}><dt className="text-slate-500">{key.replaceAll("_", " ")}</dt><dd className="font-medium text-slate-800 dark:text-slate-200">{String(value)}</dd></div>)}</dl></div>}
                {asset.reviewNotes && <div className="sm:col-span-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2.5 text-xs text-amber-900"><p className="font-semibold">Review notes</p><p className="mt-1">{asset.reviewNotes}</p></div>}
              </CardContent></Card>
            </TabsContent>

            <TabsContent value="valuations">
              <Card className="rounded-2xl"><CardHeader className="flex flex-row items-center justify-between"><CardTitle className="text-base">Valuation history</CardTitle><Button size="sm" variant="outline" disabled={busy || !["draft", "under_review", "pending_verification", "available"].includes(asset.status)} onClick={() => setValuationOpen(true)}>Add valuation</Button></CardHeader><CardContent>
                {asset.valuations?.length ? <div className="space-y-3">{asset.valuations.map((valuation) => <div key={valuation.id} className="rounded-xl border border-slate-200 p-4 text-sm dark:border-slate-700">
                  <div className="flex flex-wrap items-center justify-between gap-2"><p className="font-semibold">Version {valuation.version} · {formatMoney(valuation.assessedValue, valuation.currencyCode)}</p><Badge className={`capitalize ${statusClass(valuation.status)}`}>{statusLabel(valuation.status)}</Badge></div>
                  <p className="mt-1 text-xs text-slate-500">{valuation.valuationDate}{valuation.valuatorName ? ` · ${valuation.valuatorName}` : ""}</p>
                  {valuation.notes && <p className="mt-2 text-xs text-slate-600 dark:text-slate-300">{valuation.notes}</p>}
                  {valuation.status === "pending_review" && canReviewRole(user?.role) && <div className="mt-3 flex gap-2"><Button size="sm" disabled={busy} onClick={() => void reviewValuation(valuation.id, "verified")}>Verify</Button><Button size="sm" variant="outline" disabled={busy} onClick={() => void reviewValuation(valuation.id, "rejected")}>Reject</Button></div>}
                </div>)}</div> : <p className="text-sm text-slate-500">No valuations recorded yet.</p>}
              </CardContent></Card>
            </TabsContent>

            <TabsContent value="documents">
              <Card className="rounded-2xl"><CardHeader className="flex flex-row items-center justify-between"><CardTitle className="text-base">Document folder</CardTitle><div className="flex items-center gap-2"><select aria-label="Document type" value={docType} onChange={(event) => setDocType(event.target.value)} className="h-9 rounded-lg border border-slate-200 bg-white px-2 text-xs dark:border-slate-700 dark:bg-slate-900">{DOCUMENT_TYPES.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}</select><Button size="sm" variant="outline" disabled={busy || !documentAllowed.includes(asset.status)} onClick={() => fileInput.current?.click()}><Upload className="mr-1 h-4 w-4" /> Upload</Button></div></CardHeader><CardContent>
                {asset.documents?.length ? <div className="space-y-2">{asset.documents.map((document: CollateralDocument) => <button key={document.id} type="button" onClick={() => void api.collaterals.downloadDocument(asset.id, document.id, document.name).catch((reason) => toast.error(reason instanceof Error ? reason.message : "Download failed."))} className="flex w-full items-center gap-3 rounded-xl border border-slate-200 px-3 py-2.5 text-left text-sm hover:bg-slate-50 dark:border-slate-700 dark:hover:bg-slate-800/50"><FileText className="h-4 w-4 text-slate-400" /><span className="flex-1 font-medium">{document.name}</span><span className="text-xs text-slate-500">{DOCUMENT_TYPES.find((item) => item.value === document.documentType)?.label || document.documentType}</span></button>)}</div> : <p className="text-sm text-slate-500">No documents uploaded yet.</p>}
              </CardContent></Card>
            </TabsContent>

            <TabsContent value="pledges">
              <Card className="rounded-2xl"><CardHeader><CardTitle className="text-base">Financing pledges</CardTitle></CardHeader><CardContent>
                {asset.pledges?.length ? <div className="space-y-3">{asset.pledges.map((pledge) => <div key={pledge.id} className="rounded-xl border border-slate-200 p-4 text-sm dark:border-slate-700">
                  <div className="flex flex-wrap items-center justify-between gap-2"><p className="font-semibold">{pledge.contractReference}</p><Badge className={`capitalize ${statusClass(pledge.status)}`}>{statusLabel(pledge.status)}</Badge></div>
                  <div className="mt-2 grid grid-cols-2 gap-2 text-xs text-slate-600 dark:text-slate-300 sm:grid-cols-4"><span>Financing: {pledge.currencyCode} {pledge.financingAmount}</span><span>Collateral: {pledge.currencyCode} {pledge.collateralValue}</span><span>LTV: {pledge.ltvPercent ?? "—"}%</span><span>Pledged: {pledge.pledgedAt || "—"}</span></div>
                  {pledge.status === "released" && <p className="mt-2 text-xs text-slate-500">Released {pledge.releasedAt ? new Date(pledge.releasedAt).toLocaleDateString() : ""}{pledge.releaseReason ? ` · ${pledge.releaseReason}` : ""}</p>}
                  {pledge.status === "pledged" && canReviewRole(user?.role) && <div className="mt-3"><Button size="sm" variant="outline" disabled={busy} onClick={() => setReleaseTarget(pledge.id)}>Release collateral</Button></div>}
                </div>)}</div> : <p className="text-sm text-slate-500">This asset is not pledged to any financing contract.</p>}
              </CardContent></Card>
            </TabsContent>

            <TabsContent value="activity">
              <Card className="rounded-2xl"><CardHeader><CardTitle className="text-base">Activity history</CardTitle></CardHeader><CardContent>
                {asset.activity?.length ? <div className="space-y-2">{asset.activity.map((entry) => <div key={entry.id} className="flex items-center justify-between rounded-xl border border-slate-100 px-3 py-2.5 text-xs dark:border-slate-800"><span className="font-medium capitalize text-slate-700 dark:text-slate-300">{entry.action}</span><span className="text-slate-500">{entry.actor || "System"}{entry.occurredAt ? ` · ${new Date(entry.occurredAt).toLocaleString()}` : ""}</span></div>)}</div> : <p className="text-sm text-slate-500">No recorded activity yet.</p>}
              </CardContent></Card>
            </TabsContent>
          </Tabs>
        </div>

        <div className="space-y-4">
          <Card className="rounded-2xl"><CardHeader><CardTitle className="text-base">Verification</CardTitle></CardHeader><CardContent className="space-y-2 text-xs">
            <div className="flex justify-between"><span className="text-slate-500">Status</span><Badge className={`capitalize ${statusClass(asset.status)}`}>{statusLabel(asset.status)}</Badge></div>
            <div className="flex justify-between"><span className="text-slate-500">Submitted</span><span>{asset.submittedAt ? new Date(asset.submittedAt).toLocaleDateString() : "—"}</span></div>
            <div className="flex justify-between"><span className="text-slate-500">Documents</span><span>{asset.documents?.length ?? 0}</span></div>
            <div className="flex justify-between"><span className="text-slate-500">Pending valuations</span><span>{asset.valuations?.filter((item) => item.status === "pending_review").length ?? 0}</span></div>
          </CardContent></Card>
        </div>
      </div>

      <Dialog open={valuationOpen} onOpenChange={setValuationOpen}>
        <DialogContent className="sm:max-w-lg">
          <DialogHeader><DialogTitle>Add valuation</DialogTitle><DialogDescription>Valuations require independent review before the assessed value is used for pledging.</DialogDescription></DialogHeader>
          <form onSubmit={saveValuation} className="grid gap-4 sm:grid-cols-2">
            <label className="text-xs font-medium text-slate-600">Assessed value<input required type="number" min="0.01" step="0.01" value={valuationForm.assessed_value || ""} onChange={(event) => setValuationForm((c) => ({ ...c, assessed_value: event.target.value }))} className="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
            <label className="text-xs font-medium text-slate-600">Valuation date<input required type="date" value={valuationForm.valuation_date || ""} onChange={(event) => setValuationForm((c) => ({ ...c, valuation_date: event.target.value }))} className="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
            <label className="text-xs font-medium text-slate-600">Estimated value<input type="number" min="0" step="0.01" value={valuationForm.estimated_value || ""} onChange={(event) => setValuationForm((c) => ({ ...c, estimated_value: event.target.value }))} className="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
            <label className="text-xs font-medium text-slate-600">Market value<input type="number" min="0" step="0.01" value={valuationForm.market_value || ""} onChange={(event) => setValuationForm((c) => ({ ...c, market_value: event.target.value }))} className="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
            <label className="text-xs font-medium text-slate-600">Valuator name<input value={valuationForm.valuator_name || ""} onChange={(event) => setValuationForm((c) => ({ ...c, valuator_name: event.target.value }))} className="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
            <label className="text-xs font-medium text-slate-600">Valuator reference<input value={valuationForm.valuator_reference || ""} onChange={(event) => setValuationForm((c) => ({ ...c, valuator_reference: event.target.value }))} className="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
            <label className="text-xs font-medium text-slate-600 sm:col-span-2">Notes<textarea rows={2} value={valuationForm.notes || ""} onChange={(event) => setValuationForm((c) => ({ ...c, notes: event.target.value }))} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
            <DialogFooter className="sm:col-span-2"><Button type="button" variant="outline" onClick={() => setValuationOpen(false)}>Cancel</Button><Button type="submit" disabled={busy}>Submit valuation</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={pledgeOpen} onOpenChange={setPledgeOpen}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader><DialogTitle>Pledge {asset.name}</DialogTitle><DialogDescription>Select an active or overdue financing contract for the same customer and branch. The server verifies eligibility, snapshots the financing amount and assessed value, and enforces the configured LTV limit.</DialogDescription></DialogHeader>
          <form onSubmit={submitPledge} className="space-y-4">
            <label className="text-xs font-medium text-slate-600">Financing contract<select required value={selectedLoan} onChange={(event) => setSelectedLoan(event.target.value)} className="mt-1 h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900"><option value="">Select contract</option>{loans.map((loan) => <option key={loan.id} value={loan.id}>{loan.loanId || `Loan #${loan.id}`} · {loan.status} · outstanding {asset.currencyCode} {loan.outstanding ?? "—"}</option>)}</select></label>
            {loans.length === 0 && <p className="text-xs text-amber-700">No active or overdue contracts were found for this customer.</p>}
            <DialogFooter><Button type="button" variant="outline" onClick={() => setPledgeOpen(false)}>Cancel</Button><Button type="submit" disabled={busy || !selectedLoan} className="bg-[#D2F55C] text-[#0C0D19] hover:bg-[#C6E643]">Pledge asset</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={Boolean(releaseTarget)} onOpenChange={(open) => { if (!open) setReleaseTarget(null); }}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader><DialogTitle>Release collateral</DialogTitle><DialogDescription>The linked financing obligation must be fully settled. A different authorized officer must approve the release; it is never automatic.</DialogDescription></DialogHeader>
          <form onSubmit={submitRelease} className="space-y-4">
            <label className="text-xs font-medium text-slate-600">Release reason<textarea required minLength={10} rows={3} value={releaseReason} onChange={(event) => setReleaseReason(event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900" placeholder="e.g. Financing contract fully settled" /></label>
            <label className="text-xs font-medium text-slate-600">Release evidence (optional)<input type="file" accept=".jpg,.jpeg,.png,.pdf" onChange={(event) => setReleaseEvidence(event.target.files?.[0])} className="mt-1 block w-full text-xs text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-1.5 file:text-xs dark:text-slate-300 dark:file:bg-slate-800" /></label>
            <DialogFooter><Button type="button" variant="outline" onClick={() => setReleaseTarget(null)}>Cancel</Button><Button type="submit" disabled={busy}>Release asset</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
};
