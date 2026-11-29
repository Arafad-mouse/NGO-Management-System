import React, { useEffect, useState } from "react";
import { api } from "@/lib/api";
import type { GuarantorProfile } from "@/types/guarantor";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { toast } from "@/components/ui/toast-system";
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog";

type Props = { open: boolean; onOpenChange: (open: boolean) => void; onSaved: () => void };

export function GuaranteeAssignmentDialog({ open, onOpenChange, onSaved }: Props) {
  const [profiles, setProfiles] = useState<GuarantorProfile[]>([]);
  const [contracts, setContracts] = useState<any[]>([]);
  const [values, setValues] = useState({
    guarantor_id: "", loan_id: "", relationship: "", proposed_amount: "",
    currency_code: "USD", start_date: new Date().toISOString().slice(0, 10),
    expiry_date: "", conditions: "", consent_method: "in_person",
    terms_version: "", consented_name: "", consent_confirmed: false,
  });
  const [consentEvidence, setConsentEvidence] = useState<File | undefined>();
  const [loading, setLoading] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  useEffect(() => {
    if (!open) return;
    setLoading(true);
    setError("");
    // shortcut: contract selection reads only legacy MFI loans; replace with product-specific contract adapters when Murabaha, Ijara, and Musharaka APIs exist.
    Promise.all([
      api.guarantors.list({ status: "verified", per_page: 100 }),
      api.loans.list({ status: "active" }),
      api.loans.list({ status: "overdue" }),
    ]).then(([guarantors, active, overdue]) => {
      setProfiles(guarantors.data || []);
      setContracts([...(active.data || []), ...(overdue.data || [])]);
    }).catch((reason) => {
      setError(reason instanceof Error ? reason.message : "Financing contracts are unavailable.");
    }).finally(() => setLoading(false));
  }, [open]);

  const update = (key: string, value: string | boolean) => setValues((current) => ({ ...current, [key]: value }));
  const selectedContract = contracts.find((item) => String(item.id) === values.loan_id);

  const submit = async (event: React.FormEvent) => {
    event.preventDefault();
    if (!values.consent_confirmed) {
      setError("Confirm that the guarantor gave consent for this specific commitment.");
      return;
    }
    if (values.consent_method === "written" && !consentEvidence) {
      setError("Upload the written consent evidence.");
      return;
    }
    setBusy(true);
    setError("");
    try {
      await api.guarantees.create({
        guarantor_id: values.guarantor_id,
        loan_id: values.loan_id,
        relationship: values.relationship,
        proposed_amount: values.proposed_amount,
        currency_code: values.currency_code.toUpperCase(),
        start_date: values.start_date,
        expiry_date: values.expiry_date || null,
        conditions: values.conditions,
        consent_confirmed: values.consent_confirmed,
        consent_method: values.consent_method,
        terms_version: values.terms_version,
        consented_name: values.consented_name,
      }, consentEvidence);
      toast.success("Guarantee proposal submitted", "It is pending authorized review and is not active.");
      onSaved();
      onOpenChange(false);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Could not submit the guarantee proposal.");
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open={open} onOpenChange={(next) => { if (!busy || next) onOpenChange(next); }}>
      <DialogContent className="max-h-[94vh] max-w-3xl overflow-y-auto">
        <DialogHeader>
          <DialogTitle>Assign Guarantor</DialogTitle>
          <DialogDescription>Propose a commitment against a current eligible financing contract. Submission does not approve or activate it.</DialogDescription>
        </DialogHeader>
        <form onSubmit={submit} className="space-y-4">
          {error && <div role="alert" className="rounded-lg bg-rose-50 p-3 text-sm text-rose-800 dark:bg-rose-950/40 dark:text-rose-200">{error}</div>}
          {loading ? <p className="py-8 text-center text-sm text-slate-500">Loading verified guarantors and contracts…</p> : <>
            {!contracts.length && <p className="rounded-xl bg-amber-50 p-4 text-sm text-amber-900">No current contracts were returned by the financing API. Murabaha, Ijara and Musharaka assignment will appear only when those contract APIs are available.</p>}
            <label className="block space-y-1.5 text-sm font-medium">Verified guarantor<select required value={values.guarantor_id} onChange={(event) => update("guarantor_id", event.target.value)} className="h-11 w-full rounded-lg border border-slate-200 bg-white px-3 dark:border-slate-700 dark:bg-slate-900"><option value="">Select profile</option>{profiles.map((profile) => <option key={profile.id} value={profile.id}>{profile.reference} · {profile.fullName}</option>)}</select></label>
            <label className="block space-y-1.5 text-sm font-medium">Financing contract<select required value={values.loan_id} onChange={(event) => update("loan_id", event.target.value)} className="h-11 w-full rounded-lg border border-slate-200 bg-white px-3 dark:border-slate-700 dark:bg-slate-900"><option value="">Select eligible contract</option>{contracts.map((contract) => <option key={contract.id} value={contract.id}>{contract.loanId || contract.loanNumber || contract.id} · {contract.customer?.name || contract.customerName || "Customer"} · {contract.status}</option>)}</select></label>
            {selectedContract && <div className="grid gap-3 rounded-xl bg-[#F7F8F6] p-4 text-sm sm:grid-cols-3"><div><span className="block text-xs text-slate-500">Contract</span><strong>{selectedContract.loanId || selectedContract.loanNumber}</strong></div><div><span className="block text-xs text-slate-500">Status</span><strong className="capitalize">{selectedContract.status}</strong></div><div><span className="block text-xs text-slate-500">Outstanding</span><strong>{selectedContract.outstanding ?? selectedContract.cachedOutstanding ?? "Not provided"}</strong></div></div>}
            <div className="grid gap-3 sm:grid-cols-2">
              <label className="space-y-1.5 text-sm font-medium">Relationship to applicant<Input required value={values.relationship} onChange={(event) => update("relationship", event.target.value)} /></label>
              <label className="space-y-1.5 text-sm font-medium">Proposed coverage amount<Input required type="number" min="0.01" step="0.01" value={values.proposed_amount} onChange={(event) => update("proposed_amount", event.target.value)} /></label>
              <label className="space-y-1.5 text-sm font-medium">Currency code<Input required maxLength={3} value={values.currency_code} onChange={(event) => update("currency_code", event.target.value)} /></label>
              <label className="space-y-1.5 text-sm font-medium">Start date<Input required type="date" value={values.start_date} onChange={(event) => update("start_date", event.target.value)} /></label>
              <label className="space-y-1.5 text-sm font-medium">Expiry / review date (optional)<Input type="date" value={values.expiry_date} onChange={(event) => update("expiry_date", event.target.value)} /></label>
              <label className="space-y-1.5 text-sm font-medium">Consent method<select value={values.consent_method} onChange={(event) => update("consent_method", event.target.value)} className="h-10 rounded-lg border border-slate-200 bg-white px-3 dark:border-slate-700 dark:bg-slate-900"><option value="in_person">In person</option><option value="digital">Digital</option><option value="written">Written</option></select></label>
              <label className="space-y-1.5 text-sm font-medium">Consent terms version<Input required value={values.terms_version} onChange={(event) => update("terms_version", event.target.value)} /></label>
              <label className="space-y-1.5 text-sm font-medium">Guarantor name recorded for consent<Input required value={values.consented_name} onChange={(event) => update("consented_name", event.target.value)} /></label>
            </div>
            <label className="block space-y-1.5 text-sm font-medium">Conditions and scope (optional)<textarea value={values.conditions} onChange={(event) => update("conditions", event.target.value)} rows={3} className="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
            {values.consent_method === "written" && <label className="block space-y-1.5 text-sm font-medium">Written consent evidence<Input required type="file" accept=".pdf,.jpg,.jpeg,.png" onChange={(event) => setConsentEvidence(event.target.files?.[0])} /></label>}
            <label className="flex items-start gap-3 rounded-xl border border-slate-200 p-4 text-sm dark:border-slate-700"><input type="checkbox" required checked={values.consent_confirmed} onChange={(event) => update("consent_confirmed", event.target.checked)} className="mt-1 h-4 w-4" /><span>Specific consent for this guarantor, customer, contract, amount and conditions has been obtained and recorded.</span></label>
          </>}
          <div className="flex flex-col-reverse gap-2 border-t border-slate-100 pt-4 sm:flex-row sm:justify-end dark:border-slate-800"><Button type="button" variant="outline" onClick={() => onOpenChange(false)}>Cancel</Button><Button disabled={busy || loading || !contracts.length} isLoading={busy}>Submit for Approval</Button></div>
        </form>
      </DialogContent>
    </Dialog>
  );
}
