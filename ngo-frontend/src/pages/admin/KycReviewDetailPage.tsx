import React, { useCallback, useEffect, useState } from "react";
import { useNavigate, useParams } from "react-router-dom";
import { api } from "@/lib/api";
import { useAuthStore } from "@/store";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { EmptyState, Skeleton } from "@/components/ui/empty-state";
import { ErrorState } from "@/components/ui/error-state";
import { toast } from "@/components/ui/toast-system";
import { BadgeCheck, Download, FileText, ShieldCheck } from "@/lib/icons";

interface ReviewRow {
  id: number;
  from_status: string;
  to_status: string;
  review_notes?: string;
  reviewer_name?: string;
  reviewed_at?: string;
}

interface Registration {
  id: number;
  registration_code: string;
  status: string;
  staff_id: number;
  customer_id?: number;
  payload: Record<string, any>;
  documents: { key: string; name: string; mime: string }[];
  reviews: ReviewRow[];
  submitted_at?: string;
  reviewed_at?: string;
  review_notes?: string;
}

const statusClass = (status: string) => {
  if (status === "pending_verification") return "bg-indigo-100 text-indigo-900";
  if (status === "verified") return "bg-emerald-100 text-emerald-900";
  if (status === "rejected") return "bg-rose-100 text-rose-900";
  if (status === "requires_additional_information") return "bg-amber-100 text-amber-900";
  return "bg-slate-100 text-slate-700";
};
const label = (status: string) => status.replaceAll("_", " ");
const display = (value: unknown) => (value === null || value === undefined || value === "" ? "—" : String(value));

const Field: React.FC<{ label: string; value: unknown }> = ({ label: fieldLabel, value }) => (
  <div>
    <dt className="text-xs font-medium text-slate-500">{fieldLabel}</dt>
    <dd className="mt-0.5 text-sm text-slate-900 dark:text-slate-100">{display(value)}</dd>
  </div>
);

export const KycReviewDetailPage: React.FC = () => {
  const { id } = useParams();
  const navigate = useNavigate();
  const user = useAuthStore((state) => state.user);
  const [registration, setRegistration] = useState<Registration | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [decision, setDecision] = useState<{ action: string; title: string; notesRequired: boolean } | null>(null);
  const [notes, setNotes] = useState("");
  const [busy, setBusy] = useState(false);

  const refresh = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const result = await api.customerRegistrations.get(id as string);
      setRegistration(result.data);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Registration unavailable.");
    } finally {
      setLoading(false);
    }
  }, [id]);

  useEffect(() => { void refresh(); }, [refresh]);

  const isOwnCase = registration && user && registration.staff_id === Number(user.id);
  const canReview = registration?.status === "pending_verification" && !isOwnCase;

  const openDecision = (action: string) => {
    const meta: Record<string, { title: string; notesRequired: boolean }> = {
      verified: { title: "Verify and activate customer", notesRequired: false },
      requires_additional_information: { title: "Request additional information", notesRequired: true },
      rejected: { title: "Reject registration", notesRequired: true },
    };
    setNotes("");
    setDecision({ action, ...meta[action] });
  };

  const runDecision = async () => {
    if (!decision || !registration) return;
    setBusy(true);
    try {
      await api.customerRegistrations.review(registration.id, decision.action, notes || undefined);
      toast.success("Review decision recorded.");
      setDecision(null);
      setNotes("");
      await refresh();
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Could not record the decision.");
    } finally {
      setBusy(false);
    }
  };

  const download = async (key: string, name: string) => {
    if (!registration) return;
    try {
      const blob = await api.customerRegistrations.downloadDocument(registration.id, key);
      const url = URL.createObjectURL(blob);
      const link = document.createElement("a");
      link.href = url;
      link.download = name;
      link.click();
      URL.revokeObjectURL(url);
    } catch {
      toast.error("Document download failed.");
    }
  };

  if (loading && !registration) {
    return <div className="space-y-3 p-5 sm:p-6">{[0, 1, 2].map((k) => <Skeleton key={k} className="h-32 rounded-xl" />)}</div>;
  }
  if (error || !registration) {
    return <div className="p-5 sm:p-6"><ErrorState title="Registration unavailable" message={error || "Not found."} errorCode="KYC_DETAIL_UNAVAILABLE" onRetry={() => void refresh()} showFallbackToDemo={false} /></div>;
  }

  const payload = registration.payload || {};
  const personal = payload.personal || {};
  const address = payload.address || {};
  const identity = payload.identity || {};
  const financial = payload.financial || {};
  const consent = payload.consent || {};
  const guarantors = payload.guarantors || [];

  return (
    <div className="space-y-5 p-4 sm:p-6">
      <header className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <button className="text-xs text-slate-500 hover:underline" onClick={() => navigate("/admin/kyc-review")}>← Back to review queue</button>
          <h1 className="mt-1 text-2xl font-extrabold text-slate-900 dark:text-white">{personal.fullName || registration.registration_code}</h1>
          <div className="mt-1 flex flex-wrap items-center gap-2">
            <span className="font-mono text-xs">{registration.registration_code}</span>
            <Badge className={`capitalize ${statusClass(registration.status)}`}>{label(registration.status)}</Badge>
            <Badge variant="outline" className="capitalize">{financial.customerType || "individual"}</Badge>
          </div>
        </div>
        {canReview && <div className="flex flex-wrap gap-2">
          <Button size="sm" onClick={() => openDecision("verified")}>Verify</Button>
          <Button size="sm" variant="outline" onClick={() => openDecision("requires_additional_information")}>Request information</Button>
          <Button size="sm" variant="outline" className="text-rose-600" onClick={() => openDecision("rejected")}>Reject</Button>
        </div>}
      </header>

      {isOwnCase && registration.status === "pending_verification" && (
        <p className="flex items-center gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
          <ShieldCheck className="h-4 w-4" /> You registered this case. Maker-checker control requires a different authorized reviewer.
        </p>
      )}

      <div className="grid gap-4 lg:grid-cols-2">
        <Card className="rounded-2xl">
          <CardHeader><CardTitle className="text-base">Applicant</CardTitle></CardHeader>
          <CardContent><dl className="grid grid-cols-2 gap-3">
            <Field label="Full name" value={personal.fullName} />
            <Field label="Somali name" value={personal.somaliName} />
            <Field label="Phone" value={personal.phone} />
            <Field label="Alternate phone" value={personal.alternatePhone} />
            <Field label="Gender" value={personal.gender} />
            <Field label="Date of birth" value={personal.dateOfBirth} />
          </dl></CardContent>
        </Card>

        <Card className="rounded-2xl">
          <CardHeader><CardTitle className="text-base">Address</CardTitle></CardHeader>
          <CardContent><dl className="grid grid-cols-2 gap-3">
            <Field label="Country" value={address.country} />
            <Field label="Region" value={address.region} />
            <Field label="District" value={address.district} />
            <Field label="Neighborhood" value={address.neighborhood} />
          </dl></CardContent>
        </Card>

        <Card className="rounded-2xl">
          <CardHeader><CardTitle className="text-base">Identity</CardTitle></CardHeader>
          <CardContent><dl className="grid grid-cols-2 gap-3">
            <Field label="ID type" value={identity.type} />
            <Field label="ID number" value={identity.number} />
            <Field label="Alternative verification" value={identity.alternativeMethod} />
          </dl></CardContent>
        </Card>

        <Card className="rounded-2xl">
          <CardHeader><CardTitle className="text-base">Financial profile</CardTitle></CardHeader>
          <CardContent><dl className="grid grid-cols-2 gap-3">
            <Field label="Employment status" value={financial.employmentStatus} />
            <Field label="Occupation" value={financial.occupation} />
            <Field label="Business name" value={financial.businessName} />
            <Field label="Business type" value={financial.businessType} />
            <Field label="Business sector" value={financial.businessSector} />
            <Field label="Financing purpose" value={financial.purpose} />
            <Field label="Product interest" value={financial.product} />
            <Field label="Requested amount" value={financial.requestedAmount} />
          </dl></CardContent>
        </Card>
      </div>

      <Card className="rounded-2xl">
        <CardHeader><CardTitle className="flex items-center gap-2 text-base"><FileText className="h-4 w-4" /> Documents</CardTitle></CardHeader>
        <CardContent>
          {registration.documents?.length ? <div className="space-y-2">
            {registration.documents.map((doc) => <div key={doc.key} className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-200 px-3 py-2 dark:border-slate-700">
              <div className="min-w-0">
                <p className="text-sm font-medium">{doc.name}</p>
                <p className="text-xs text-slate-500">{doc.key} · {doc.mime}</p>
              </div>
              <Button variant="outline" size="sm" onClick={() => void download(doc.key, doc.name)}><Download className="mr-1 h-4 w-4" /> Download</Button>
            </div>)}
          </div> : <EmptyState title="No documents" description="No supporting documents were uploaded with this registration." variant="general" />}
        </CardContent>
      </Card>

      {guarantors.length > 0 && <Card className="rounded-2xl">
        <CardHeader><CardTitle className="text-base">Guarantors</CardTitle></CardHeader>
        <CardContent><div className="space-y-2">
          {guarantors.map((guarantor: any, index: number) => <div key={guarantor.id ?? index} className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-200 px-3 py-2 dark:border-slate-700">
            <div>
              <p className="text-sm font-medium">{display(guarantor.fullName)} <span className="text-xs text-slate-500">· {display(guarantor.relationship)}</span></p>
              <p className="text-xs text-slate-500">{display(guarantor.phone)}{guarantor.identificationNumber ? ` · ID ${guarantor.identificationNumber}` : ""}</p>
            </div>
            {guarantor.verificationStatus && <Badge className={`capitalize ${statusClass(guarantor.verificationStatus)}`}>{label(guarantor.verificationStatus)}</Badge>}
          </div>)}
        </div></CardContent>
      </Card>}

      <Card className="rounded-2xl">
        <CardHeader><CardTitle className="flex items-center gap-2 text-base"><BadgeCheck className="h-4 w-4" /> Review history</CardTitle></CardHeader>
        <CardContent>
          {registration.reviews?.length ? <div className="space-y-2">
            {registration.reviews.map((review) => <div key={review.id} className="rounded-lg border border-slate-200 px-3 py-2 dark:border-slate-700">
              <div className="flex flex-wrap items-center gap-2">
                <Badge className={`capitalize ${statusClass(review.to_status)}`}>{label(review.to_status)}</Badge>
                <span className="text-xs text-slate-500">by {review.reviewer_name || "reviewer"}{review.reviewed_at ? ` · ${new Date(review.reviewed_at).toLocaleString()}` : ""}</span>
              </div>
              {review.review_notes && <p className="mt-1 text-sm text-slate-700 dark:text-slate-300">{review.review_notes}</p>}
            </div>)}
          </div> : <EmptyState title="No review decisions yet" description="Decisions appear here immutably once a reviewer acts." variant="general" />}
        </CardContent>
      </Card>

      <Card className="rounded-2xl">
        <CardHeader><CardTitle className="text-base">Consent</CardTitle></CardHeader>
        <CardContent><dl className="grid grid-cols-2 gap-3 sm:grid-cols-3">
          <Field label="Accuracy confirmed" value={consent.accurate ? "Yes" : "No"} />
          <Field label="Data processing consent" value={consent.dataProcessing ? "Yes" : "No"} />
          <Field label="Signature name" value={consent.signatureName} />
        </dl></CardContent>
      </Card>

      <Dialog open={!!decision} onOpenChange={(open) => { if (!open) setDecision(null); }}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{decision?.title}</DialogTitle>
            <DialogDescription>
              {registration.registration_code} — {personal.fullName}. {decision?.action === "verified"
                ? "Verifying creates the active customer record. This decision is recorded in the review history."
                : "The applicant and registering officer will see this outcome and your notes."}
            </DialogDescription>
          </DialogHeader>
          <label className="text-xs font-medium text-slate-600">Notes{decision?.notesRequired ? " (required)" : " (optional)"}
            <textarea rows={3} value={notes} onChange={(e) => setNotes(e.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900" />
          </label>
          <DialogFooter>
            <Button variant="outline" onClick={() => setDecision(null)}>Cancel</Button>
            <Button disabled={busy || (decision?.notesRequired && !notes.trim())} onClick={() => void runDecision()}>Confirm</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
};
