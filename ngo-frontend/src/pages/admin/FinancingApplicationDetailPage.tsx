import React, { useCallback, useEffect, useState } from "react";
import { useNavigate, useParams } from "react-router-dom";
import { api } from "@/lib/api";
import type { FinancingApplication } from "@/types/financing";
import { useAuthStore } from "@/store";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { toast } from "@/components/ui/toast-system";
import { ArrowLeft, Check, Download, Edit2, FileText, Upload, X } from "@/lib/icons";

const statusClass = (status: string) => {
  if (status === "approved") return "bg-[#EBF9BB] text-[#0C0D19]";
  if (["submitted", "resubmitted", "under_review"].includes(status)) return "bg-indigo-100 text-indigo-900";
  if (status === "returned_for_correction") return "bg-amber-100 text-amber-900";
  if (["rejected", "cancelled"].includes(status)) return "bg-rose-100 text-rose-800";
  return "bg-slate-100 text-slate-700";
};
const statusLabel = (status: string) => status.replaceAll("_", " ");
const productLabel = (product: string) => product.charAt(0).toUpperCase() + product.slice(1);
const money = (value: string | null | undefined, currency: string) =>
  value === null || value === undefined ? "—" : `${currency} ${value}`;
const canReview = (role?: string) => ["admin", "manager"].includes(String(role));
const DOC_TYPES: Record<string, string> = {
  identification: "Identification", business_registration: "Business registration",
  supplier_quotation: "Supplier quotation", asset_specification: "Asset specification",
  business_plan: "Business plan", financial_statement: "Financial statement",
  agreement: "Agreement", supporting: "Supporting", other: "Other",
};

const PAYLOAD_LABELS: Record<string, Record<string, string>> = {
  murabaha: {
    murabaha_category: "Category", description: "Description", quantity: "Quantity",
    supplier: "Supplier", supplier_contact: "Supplier contact",
    estimated_purchase_cost: "Est. purchase cost", intended_use: "Intended use",
    supplier_quotation_ref: "Quotation ref",
  },
  ijara: {
    asset_description: "Asset", asset_category: "Asset category", supplier: "Supplier",
    estimated_acquisition_cost: "Est. acquisition cost", intended_use: "Intended use",
    lease_duration_months: "Lease months", rental_frequency: "Rental frequency",
    asset_location: "Asset location",
  },
  musharaka: {
    investment_category: "Investment category", business_name: "Business", business_sector: "Sector",
    business_description: "Description", business_location: "Location",
    business_plan_summary: "Business plan", existing_valuation: "Existing valuation",
    total_capital_requirement: "Total capital", applicant_contribution: "Applicant contribution",
    requested_contribution: "Requested contribution", ownership_percent: "Ownership %",
    profit_share_percent: "Profit share %", management_responsibilities: "Management",
  },
};

const ASSESSMENT_LABELS: Record<string, string> = {
  monthly_income: "Monthly income", monthly_expenses: "Monthly expenses",
  existing_obligations: "Existing obligations", business_revenue: "Business revenue",
  business_expenses: "Business expenses", affordability_notes: "Affordability notes",
  risk_notes: "Risk notes",
};

export const FinancingApplicationDetailPage: React.FC = () => {
  const { id } = useParams<{ id: string }>();
  const navigate = useNavigate();
  const user = useAuthStore((state) => state.user);
  const basePath = user?.role === "staff" ? "/staff" : "/admin";
  const [application, setApplication] = useState<FinancingApplication | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [tab, setTab] = useState("overview");
  const [decision, setDecision] = useState<{ action: string; title: string; notesRequired: boolean } | null>(null);
  const [notes, setNotes] = useState("");
  const [docType, setDocType] = useState("identification");
  const [docFile, setDocFile] = useState<File | null>(null);
  const [busy, setBusy] = useState(false);

  const refresh = useCallback(async () => {
    if (!id) return;
    setLoading(true);
    setError("");
    try {
      const result = await api.financingApplications.get(id);
      setApplication(result.data);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Could not load the application.");
    } finally {
      setLoading(false);
    }
  }, [id]);

  useEffect(() => { void refresh(); }, [refresh]);

  const runDecision = async () => {
    if (!application || !decision) return;
    setBusy(true);
    try {
      const result = await api.financingApplications.decide(application.id, { action: decision.action, notes: notes || undefined });
      setApplication(result.data);
      setDecision(null);
      setNotes("");
      toast.success("Decision recorded.");
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Could not record the decision.");
    } finally {
      setBusy(false);
    }
  };

  const submit = async () => {
    if (!application) return;
    setBusy(true);
    try {
      const result = await api.financingApplications.submit(application.id);
      setApplication(result.data);
      toast.success("Application submitted.");
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Could not submit the application.");
    } finally {
      setBusy(false);
    }
  };

  const upload = async () => {
    if (!application || !docFile) { toast.error("Choose a file first."); return; }
    setBusy(true);
    try {
      const result = await api.financingApplications.uploadDocument(application.id, docType, docFile);
      setApplication(result.data);
      setDocFile(null);
      toast.success("Document uploaded.");
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Could not upload the document.");
    } finally {
      setBusy(false);
    }
  };

  const reviewLink = async (kind: "guarantors" | "collaterals", linkId: string, status: string) => {
    if (!application) return;
    try {
      const fn = kind === "guarantors" ? api.financingApplications.reviewGuarantorLink : api.financingApplications.reviewCollateralLink;
      const result = await fn(application.id, linkId, { status });
      setApplication(result.data);
      toast.success("Link review recorded.");
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Could not update the link.");
    }
  };

  if (loading) return <div className="p-6 text-sm text-slate-500">Loading application…</div>;
  if (error || !application) return <div className="p-6"><p className="text-sm text-rose-600">{error || "Application not found."}</p><Button variant="outline" className="mt-3" onClick={() => navigate(`${basePath}/financing-applications`)}>Back to applications</Button></div>;

  const editable = ["draft", "returned_for_correction"].includes(application.status);
  const submittable = ["draft", "returned_for_correction"].includes(application.status);
  const payloadLabels = PAYLOAD_LABELS[application.product] || {};

  return (
    <div className="space-y-5 p-4 sm:p-6">
      <header className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <Button variant="ghost" size="sm" onClick={() => navigate(`${basePath}/financing-applications`)}><ArrowLeft className="mr-1 h-4 w-4" /> Applications</Button>
          <div className="mt-2 flex flex-wrap items-center gap-3">
            <h1 className="text-2xl font-extrabold text-slate-900 dark:text-white">{application.reference}</h1>
            <Badge className={`capitalize ${statusClass(application.status)}`}>{statusLabel(application.status)}</Badge>
            <Badge variant="outline" className="capitalize">{productLabel(application.product)}</Badge>
          </div>
          <p className="mt-1 text-sm text-slate-600 dark:text-slate-300">{application.customer?.name} · {money(application.requestedAmount, application.currencyCode)} · {application.branch?.name}</p>
        </div>
        <div className="flex flex-wrap gap-2">
          {editable && <Button variant="outline" onClick={() => navigate(`${basePath}/financing-applications/${application.id}/edit`)}><Edit2 className="mr-1 h-4 w-4" /> Edit draft</Button>}
          {submittable && <Button className="bg-[#D2F55C] text-[#0C0D19] hover:bg-[#C6E643]" disabled={busy} onClick={() => void submit()}>{application.status === "returned_for_correction" ? "Resubmit" : "Submit"}</Button>}
          {canReview(user?.role) && ["submitted", "resubmitted"].includes(application.status) && <Button onClick={() => setDecision({ action: "start_review", title: "Start review", notesRequired: false })}>Start review</Button>}
          {canReview(user?.role) && application.status === "under_review" && <>
            <Button onClick={() => setDecision({ action: "approve", title: "Approve application", notesRequired: false })}><Check className="mr-1 h-4 w-4" /> Approve</Button>
            <Button variant="outline" onClick={() => setDecision({ action: "return", title: "Return for correction", notesRequired: true })}>Return</Button>
            <Button variant="outline" className="text-rose-600" onClick={() => setDecision({ action: "reject", title: "Reject application", notesRequired: true })}><X className="mr-1 h-4 w-4" /> Reject</Button>
          </>}
          {(["draft", "submitted", "resubmitted", "returned_for_correction"].includes(application.status)) && (canReview(user?.role) || String(application.createdBy) === String(user?.id)) && <Button variant="ghost" className="text-slate-500" onClick={() => setDecision({ action: "cancel", title: "Cancel application", notesRequired: false })}>Cancel</Button>}
        </div>
      </header>

      {application.decisionReason && <div className="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm dark:border-slate-700 dark:bg-slate-900/50"><span className="font-semibold">Decision note: </span>{application.decisionReason}</div>}

      <div className="flex gap-1 overflow-x-auto border-b border-slate-200 dark:border-slate-800">
        {["overview", "details", "assessment", "links", "documents", "activity"].map((name) => (
          <button key={name} onClick={() => setTab(name)} className={`px-4 py-2 text-sm font-semibold capitalize ${tab === name ? "border-b-2 border-[#0C0D19] text-[#0C0D19] dark:border-white dark:text-white" : "text-slate-500"}`}>{name}</button>
        ))}
      </div>

      {tab === "overview" && <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        {[
          ["Customer", application.customer?.name || "—"], ["Customer type", application.customerType],
          ["KYC status", application.customer?.kycStatus?.replaceAll("_", " ") || "—"],
          ["Branch", application.branch?.name || "—"], ["Officer", application.assignedOfficer?.name || "Unassigned"],
          ["Submitted", application.submittedAt ? new Date(application.submittedAt).toLocaleDateString() : "—"],
          ["Decided", application.decidedAt ? new Date(application.decidedAt).toLocaleDateString() : "—"],
          ["Created by", application.creator?.name || "—"], ["Submitted by", application.submitter?.name || "—"],
        ].map(([k, v]) => <div key={k} className="rounded-xl border border-slate-200 p-4 dark:border-slate-700"><p className="text-xs text-slate-500">{k}</p><p className="mt-1 font-semibold">{v}</p></div>)}
      </div>}

      {tab === "details" && <Card className="rounded-2xl"><CardContent className="pt-6"><dl className="grid gap-3 sm:grid-cols-2">{Object.entries(payloadLabels).map(([key, text]) => <div key={key} className="rounded-lg bg-slate-50 p-3 dark:bg-slate-900/50"><dt className="text-xs text-slate-500">{text}</dt><dd className="mt-1 text-sm font-medium">{String((application.productPayload || {})[key] ?? "—")}</dd></div>)}</dl></CardContent></Card>}

      {tab === "assessment" && <Card className="rounded-2xl"><CardContent className="pt-6"><dl className="grid gap-3 sm:grid-cols-2">{Object.entries(ASSESSMENT_LABELS).map(([key, text]) => { const v = (application.assessment || {})[key]; return <div key={key} className="rounded-lg bg-slate-50 p-3 dark:bg-slate-900/50"><dt className="text-xs text-slate-500">{text}</dt><dd className="mt-1 whitespace-pre-wrap text-sm font-medium">{v === undefined || v === null || v === "" ? "—" : String(v)}</dd></div>; })}</dl></CardContent></Card>}

      {tab === "links" && <div className="grid gap-4 lg:grid-cols-2">
        <Card className="rounded-2xl"><CardHeader><CardTitle className="text-base">Guarantors</CardTitle></CardHeader><CardContent className="space-y-2">
          {(application.guarantors || []).length ? application.guarantors!.map((link) => <div key={link.id} className="flex items-center justify-between rounded-lg border border-slate-200 px-3 py-2 text-sm dark:border-slate-700">
            <div><p className="font-medium">{link.guarantor?.name || link.guarantorId}</p><p className="text-xs text-slate-500">{link.guarantor?.reference} · {link.guarantor?.phone}</p></div>
            <div className="flex items-center gap-2"><Badge className="capitalize bg-slate-100 text-slate-700">{link.status.replaceAll("_", " ")}</Badge>{canReview(user?.role) && application.status === "under_review" && <><Button size="sm" variant="outline" onClick={() => void reviewLink("guarantors", link.id, "accepted")}>Accept</Button><Button size="sm" variant="outline" className="text-rose-600" onClick={() => void reviewLink("guarantors", link.id, "rejected")}>Reject</Button></>}</div>
          </div>) : <p className="text-sm text-slate-500">No guarantors linked.</p>}
        </CardContent></Card>
        <Card className="rounded-2xl"><CardHeader><CardTitle className="text-base">Collateral</CardTitle></CardHeader><CardContent className="space-y-2">
          {(application.collaterals || []).length ? application.collaterals!.map((link) => <div key={link.id} className="flex items-center justify-between rounded-lg border border-slate-200 px-3 py-2 text-sm dark:border-slate-700">
            <div><p className="font-medium">{link.collateral?.name || link.collateralAssetId}</p><p className="text-xs text-slate-500">{link.collateral?.reference} · {money(link.collateral?.assessedValue, link.collateral?.currencyCode || "")}</p></div>
            <div className="flex items-center gap-2"><Badge className="capitalize bg-slate-100 text-slate-700">{link.status.replaceAll("_", " ")}</Badge>{canReview(user?.role) && application.status === "under_review" && <><Button size="sm" variant="outline" onClick={() => void reviewLink("collaterals", link.id, "accepted")}>Accept</Button><Button size="sm" variant="outline" className="text-rose-600" onClick={() => void reviewLink("collaterals", link.id, "rejected")}>Reject</Button></>}</div>
          </div>) : <p className="text-sm text-slate-500">No collateral linked.</p>}
        </CardContent></Card>
      </div>}

      {tab === "documents" && <Card className="rounded-2xl"><CardContent className="space-y-4 pt-6">
        {!application.status.match(/approved|rejected|cancelled/) && <div className="flex flex-wrap items-end gap-2">
          <label className="text-xs font-medium text-slate-600">Type<select value={docType} onChange={(e) => setDocType(e.target.value)} className="mt-1 h-10 rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900">{Object.entries(DOC_TYPES).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</select></label>
          <label className="text-xs font-medium text-slate-600">File<input type="file" accept=".jpg,.jpeg,.png,.webp,.pdf" onChange={(e) => setDocFile(e.target.files?.[0] || null)} className="mt-1 block text-sm" /></label>
          <Button variant="outline" disabled={!docFile || busy} onClick={() => void upload()}><Upload className="mr-1 h-4 w-4" /> Upload</Button>
        </div>}
        <ul className="space-y-2">{(application.documents || []).map((d) => <li key={d.id} className="flex items-center justify-between rounded-lg border border-slate-200 px-3 py-2 text-sm dark:border-slate-700"><span className="flex items-center gap-2"><FileText className="h-4 w-4 text-slate-400" />{d.name} <span className="text-xs text-slate-400">{DOC_TYPES[d.documentType] || d.documentType}</span></span><Button variant="ghost" size="sm" onClick={() => void api.financingApplications.downloadDocument(application.id, d.id, d.name).catch((r) => toast.error(r.message))}><Download className="mr-1 h-4 w-4" /> Get</Button></li>)}</ul>
        {!application.documents?.length && <p className="text-sm text-slate-500">No documents uploaded.</p>}
      </CardContent></Card>}

      {tab === "activity" && <Card className="rounded-2xl"><CardContent className="space-y-3 pt-6">
        {(application.activity || []).length ? application.activity!.map((entry) => <div key={entry.id} className="flex items-center justify-between rounded-lg border border-slate-100 px-3 py-2 text-sm dark:border-slate-800"><span className="capitalize">{entry.action}</span><span className="text-xs text-slate-500">{entry.actor || "system"}{entry.occurredAt ? ` · ${new Date(entry.occurredAt).toLocaleString()}` : ""}</span></div>) : <p className="text-sm text-slate-500">No activity recorded.</p>}
      </CardContent></Card>}

      <Dialog open={!!decision} onOpenChange={(open) => { if (!open) setDecision(null); }}>
        <DialogContent>
          <DialogHeader><DialogTitle>{decision?.title}</DialogTitle><DialogDescription>{decision?.action === "approve" ? "Approving records the decision only — it does not create a contract or post financial transactions." : "This decision is recorded in the application audit trail."}</DialogDescription></DialogHeader>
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
