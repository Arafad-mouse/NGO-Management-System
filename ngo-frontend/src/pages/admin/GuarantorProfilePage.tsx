import React, { useCallback, useEffect, useState } from "react";
import { useNavigate, useParams } from "react-router-dom";
import { api } from "@/lib/api";
import type { GuaranteeCommitment, GuarantorProfile } from "@/types/guarantor";
import { useAuthStore } from "@/store";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { toast } from "@/components/ui/toast-system";
import { ArrowLeft, FileText, ShieldCheck, HandCoins } from "@/lib/icons";

const Fact = ({ label, value }: { label: string; value?: string | null }) => (
  <div className="flex items-start justify-between gap-3 border-b border-slate-100 py-2.5 text-sm last:border-0 dark:border-slate-800">
    <span className="text-slate-500">{label}</span><span className="max-w-[62%] text-right font-medium text-slate-800 dark:text-slate-200">{value || "—"}</span>
  </div>
);

export const GuarantorProfilePage: React.FC = () => {
  const { id = "" } = useParams<{ id: string }>();
  const navigate = useNavigate();
  const user = useAuthStore((state) => state.user);
  const [profile, setProfile] = useState<GuarantorProfile | null>(null);
  const [guarantees, setGuarantees] = useState<GuaranteeCommitment[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [assessment, setAssessment] = useState({ currency_code: "USD", monthly_income: "", additional_income: "", existing_obligations: "", employment_notes: "" });
  const [savingAssessment, setSavingAssessment] = useState(false);

  const refresh = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const [profileResponse, guaranteeResponse] = await Promise.all([
        api.guarantors.get(id),
        api.guarantees.list({ guarantor_id: id, per_page: 100 }),
      ]);
      setProfile(profileResponse.data);
      setGuarantees(guaranteeResponse.data || []);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Guarantor profile is unavailable.");
    } finally {
      setLoading(false);
    }
  }, [id]);

  useEffect(() => { void refresh(); }, [refresh]);
  const backPath = user?.role === "staff" ? "/staff/guarantors" : "/admin/guarantors";

  const saveAssessment = async (event: React.FormEvent) => {
    event.preventDefault();
    setSavingAssessment(true);
    try {
      await api.guarantors.createAssessment(id, assessment);
      await refresh();
      toast.success("Financial assessment submitted for review.");
      setAssessment((current) => ({ ...current, monthly_income: "", additional_income: "", existing_obligations: "", employment_notes: "" }));
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Assessment service is unavailable.");
    } finally {
      setSavingAssessment(false);
    }
  };

  const verifyAssessment = async (assessmentId: string) => {
    try {
      await api.guarantors.reviewAssessment(id, assessmentId, { status: "verified" });
      await refresh();
      toast.success("Financial assessment verified.");
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Could not verify this assessment.");
    }
  };

  const deactivate = async () => {
    if (!profile || !window.confirm("Deactivate this verified guarantor profile? Active commitments prevent deactivation.")) return;
    try {
      await api.guarantors.deactivate(profile.id);
      await refresh();
      toast.success("Guarantor profile deactivated.");
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Could not deactivate the guarantor.");
    }
  };

  if (loading && !profile) return <div className="space-y-4 p-5"><div className="h-8 w-52 animate-pulse rounded bg-slate-200" /><div className="grid gap-4 lg:grid-cols-[280px_minmax(0,1fr)_260px]"><div className="h-96 animate-pulse rounded-xl bg-slate-100" /><div className="h-96 animate-pulse rounded-xl bg-slate-100" /><div className="h-96 animate-pulse rounded-xl bg-slate-100" /></div></div>;
  if (error || !profile) return <div className="p-5"><Card className="p-5"><p role="alert" className="text-sm text-rose-700">{error || "Guarantor profile not found."}</p><Button variant="outline" className="mt-4" onClick={() => navigate(backPath)}>Back to directory</Button></Card></div>;

  const canDeactivate = ["admin", "manager"].includes(String(user?.role)) && profile.status === "verified" && !guarantees.some((item) => item.status === "active");
  const exposure = profile.activeExposureByCurrency?.map((row) => `${row.currencyCode} ${row.amount}`) || [];
  const pending = guarantees.filter((item) => item.status === "pending_approval").length;

  return (
    <div className="space-y-5 p-4 sm:p-6">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <Button variant="ghost" onClick={() => navigate(backPath)}><ArrowLeft className="mr-2 h-4 w-4" /> Back to Guarantors</Button>
        {canDeactivate && <Button variant="outline" onClick={() => void deactivate()}>Deactivate profile</Button>}
      </div>
      <div className="grid items-start gap-4 xl:grid-cols-[280px_minmax(0,1fr)_260px]">
        <Card className="rounded-2xl">
          <CardContent className="space-y-5 p-5">
            <div className="flex flex-col items-center text-center">
              <Avatar className="mt-3 h-20 w-20"><AvatarFallback className="bg-[#F2F3FF] text-lg font-bold text-[#0C0D19]">{profile.fullName.split(/\s+/).map((part) => part[0]).slice(0, 2).join("").toUpperCase()}</AvatarFallback></Avatar>
              <h1 className="mt-3 text-lg font-extrabold text-slate-900 dark:text-white">{profile.fullName}</h1>
              <span className="mt-1 rounded-md bg-[#F2F3FF] px-2 py-1 font-mono text-xs font-semibold text-[#0C0D19]">{profile.reference}</span>
              <Badge className="mt-3 capitalize">{profile.status.replaceAll("_", " ")}</Badge>
              <p className="mt-2 text-sm text-slate-600 dark:text-slate-300">{profile.occupation || "Occupation not recorded"}</p>
            </div>
            <section className="border-t border-slate-100 pt-4 dark:border-slate-800"><h2 className="text-sm font-bold">Contact Information</h2><Fact label="Primary phone" value={profile.phone} /><Fact label="Alternative phone" value={profile.alternatePhone} /><Fact label="Email" value={profile.email} /></section>
            <section className="border-t border-slate-100 pt-4 dark:border-slate-800"><h2 className="flex items-center gap-2 text-sm font-bold"><ShieldCheck className="h-4 w-4 text-[#6D6E75]" /> Identity & KYC</h2><Fact label="Identity type" value={profile.identityType} /><Fact label="Identity number" value={profile.identityNumberMasked} /></section>
            <section className="border-t border-slate-100 pt-4 dark:border-slate-800"><h2 className="text-sm font-bold">Address</h2><Fact label="Address" value={profile.address} /><Fact label="Neighborhood" value={profile.district} /><Fact label="Region" value={profile.region} /></section>
          </CardContent>
        </Card>

        <Card className="min-w-0 rounded-2xl">
          <CardHeader><CardTitle className="text-base">Guarantor Workspace</CardTitle></CardHeader>
          <CardContent>
            <Tabs defaultValue="overview">
              <TabsList className="h-auto max-w-full flex-wrap justify-start">
                <TabsTrigger value="overview">Overview</TabsTrigger><TabsTrigger value="guarantees">Guarantees</TabsTrigger><TabsTrigger value="assessment">Financial Assessment</TabsTrigger><TabsTrigger value="documents">Documents</TabsTrigger><TabsTrigger value="activity">Activity</TabsTrigger>
              </TabsList>
              <TabsContent value="overview"><div className="grid gap-4 sm:grid-cols-2"><section className="rounded-xl bg-[#F7F8F6] p-4"><h2 className="flex items-center gap-2 text-sm font-semibold"><ShieldCheck className="h-4 w-4" /> Profile verification</h2><p className="mt-3 text-sm capitalize">{profile.status.replaceAll("_", " ")}</p><p className="mt-2 text-xs text-slate-500">Profile verification does not approve any guarantee commitment.</p></section><section className="rounded-xl bg-[#F7F8F6] p-4"><h2 className="flex items-center gap-2 text-sm font-semibold"><HandCoins className="h-4 w-4" /> Guarantee exposure</h2><p className="mt-3 text-sm">{exposure.join(" · ") || "No active exposure recorded"}</p><p className="mt-2 text-xs text-slate-500">{pending} pending proposal(s) excluded from active exposure.</p></section></div>
                <section className="mt-5"><h2 className="mb-2 text-sm font-bold">Linked Customers</h2>{profile.linkedCustomers?.length ? profile.linkedCustomers.map((customer) => <div key={customer.id} className="flex justify-between border-b py-3 text-sm"><span>{customer.name}</span><span className="font-mono text-xs text-slate-500">{customer.reference}</span></div>) : <p className="text-sm text-slate-500">No customer relationship is recorded.</p>}</section>
              </TabsContent>
              <TabsContent value="guarantees" className="space-y-3">{guarantees.length ? guarantees.map((item) => <div key={item.id} className="rounded-xl bg-[#F7F8F6] p-4"><div className="flex flex-wrap justify-between gap-2"><strong>{item.reference} · {item.contractReference}</strong><Badge className="capitalize">{item.status.replaceAll("_", " ")}</Badge></div><p className="mt-2 text-sm">{item.currencyCode} {item.approvedAmount || item.proposedAmount} · {item.customer?.name || "Customer"}</p><p className="mt-1 text-xs text-slate-500">{item.startDate}{item.expiryDate ? ` — ${item.expiryDate}` : ""}</p></div>) : <p className="py-6 text-center text-sm text-slate-500">No guarantees are linked to this profile.</p>}</TabsContent>
              <TabsContent value="assessment" className="space-y-5">
                {profile.assessments?.map((item) => <div key={item.id} className="rounded-xl bg-[#F7F8F6] p-4"><div className="flex justify-between gap-2"><strong>{item.currencyCode} assessment · v{item.id}</strong><Badge className="capitalize">{item.status.replaceAll("_", " ")}</Badge></div><p className="mt-2 text-xs text-slate-600">Existing obligations: {item.data.existing_obligations || item.data.existingObligations || "Not provided"}</p>{item.status === "pending_review" && ["admin", "manager"].includes(String(user?.role)) && <Button className="mt-3" size="sm" onClick={() => void verifyAssessment(item.id)}>Verify assessment</Button>}</div>)}
                {profile.status === "verified" ? <form onSubmit={(event) => void saveAssessment(event)} className="grid gap-3 sm:grid-cols-2">
                  <label className="space-y-1.5 text-sm font-medium">Currency code<Input required maxLength={3} value={assessment.currency_code} onChange={(event) => setAssessment((current) => ({ ...current, currency_code: event.target.value.toUpperCase() }))} /></label>
                  <label className="space-y-1.5 text-sm font-medium">Monthly income<Input required type="number" min="0" step="0.01" value={assessment.monthly_income} onChange={(event) => setAssessment((current) => ({ ...current, monthly_income: event.target.value }))} /></label>
                  <label className="space-y-1.5 text-sm font-medium">Additional income<Input type="number" min="0" step="0.01" value={assessment.additional_income} onChange={(event) => setAssessment((current) => ({ ...current, additional_income: event.target.value }))} /></label>
                  <label className="space-y-1.5 text-sm font-medium">Existing obligations<Input type="number" min="0" step="0.01" value={assessment.existing_obligations} onChange={(event) => setAssessment((current) => ({ ...current, existing_obligations: event.target.value }))} /></label>
                  <label className="space-y-1.5 text-sm font-medium sm:col-span-2">Employment notes<textarea value={assessment.employment_notes} onChange={(event) => setAssessment((current) => ({ ...current, employment_notes: event.target.value }))} rows={3} className="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
                  <p className="text-xs leading-5 text-slate-500 sm:col-span-2">This is an assessment record. The system does not infer eligible guarantee capacity from income alone.</p>
                  <div className="sm:col-span-2"><Button disabled={savingAssessment} isLoading={savingAssessment}>Submit assessment for review</Button></div>
                </form> : <p className="text-sm text-slate-500">Financial assessment is available after KYC verification.</p>}
              </TabsContent>
              <TabsContent value="documents">{profile.documents?.length ? <div className="space-y-2">{profile.documents.map((document) => <div key={document.id} className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-100 p-3 dark:border-slate-800"><div className="flex items-center gap-3"><FileText className="h-4 w-4 text-slate-500" /><div><p className="text-sm font-medium">{document.name}</p><p className="text-xs text-slate-500">{document.documentType} · {document.mimeType}</p></div></div><Badge className="capitalize">{document.status.replaceAll("_", " ")}</Badge></div>)}</div> : <p className="py-6 text-center text-sm text-slate-500">No supporting documents have been uploaded.</p>}</TabsContent>
              <TabsContent value="activity">{profile.activity?.length ? <div className="space-y-3">{profile.activity.map((event) => <div key={event.id} className="border-l-2 border-slate-200 pl-4"><p className="text-sm font-semibold">{event.action}</p><p className="text-xs text-slate-500">{event.actor || "Authorized user"} · {new Date(event.occurredAt).toLocaleString()}</p>{event.details && <p className="mt-1 text-sm">{event.details}</p>}</div>)}</div> : <p className="py-6 text-center text-sm text-slate-500">Activity history has not been returned by the API.</p>}</TabsContent>
            </Tabs>
          </CardContent>
        </Card>

        <aside className="space-y-4">
          <Card className="rounded-2xl"><CardHeader><CardTitle className="text-sm">Verification</CardTitle></CardHeader><CardContent><Badge className="capitalize">{profile.status.replaceAll("_", " ")}</Badge><p className="mt-3 text-xs leading-5 text-slate-500">KYC, consent and guarantee approval are separate lifecycle controls.</p></CardContent></Card>
          <Card className="rounded-2xl"><CardHeader><CardTitle className="text-sm">Active guarantees</CardTitle></CardHeader><CardContent><p className="text-3xl font-extrabold tabular-nums">{guarantees.filter((item) => item.status === "active").length}</p><p className="mt-2 text-xs text-slate-500">{exposure.join(" · ") || "No active exposure"}</p></CardContent></Card>
          <Card className="rounded-2xl"><CardHeader><CardTitle className="text-sm">Available capacity</CardTitle></CardHeader><CardContent><p className="text-sm font-semibold">Not calculated</p><p className="mt-2 text-xs leading-5 text-slate-500">Institutional eligibility policy is not configured. No capacity is inferred from profile data.</p></CardContent></Card>
          <Card className="rounded-2xl"><CardHeader><CardTitle className="text-sm">Linked customers</CardTitle></CardHeader><CardContent><p className="text-3xl font-extrabold tabular-nums">{profile.linkedCustomers?.length ?? "—"}</p></CardContent></Card>
        </aside>
      </div>
    </div>
  );
};
