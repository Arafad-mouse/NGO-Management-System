import React, { useCallback, useEffect, useMemo, useState } from "react";
import { useNavigate, useParams } from "react-router-dom";
import { api } from "@/lib/api";
import type { FinancingApplication, FinancingProduct } from "@/types/financing";
import { useAuthStore, useBranchStore } from "@/store";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Badge } from "@/components/ui/badge";
import { toast } from "@/components/ui/toast-system";
import { ArrowLeft, ArrowRight, Audit, Check, CreditCard, Eye, FileText, FolderOpen, Upload, User, UserShield } from "@/lib/icons";

const PRODUCTS: { value: FinancingProduct; label: string; description: string }[] = [
  { value: "murabaha", label: "Murabaha", description: "Asset or inventory purchase and resale financing" },
  { value: "ijara", label: "Ijara", description: "Asset leasing with rental schedule" },
  { value: "musharaka", label: "Musharaka", description: "Business investment and profit-sharing partnership" },
];

const STEPS = ["Customer", "Product", "Details", "Assessment", "Guarantors & Collateral", "Documents", "Review"];
const STEP_ICONS = [User, CreditCard, FileText, Audit, UserShield, FolderOpen, Eye];

const DOCUMENT_TYPES: { value: string; label: string }[] = [
  { value: "identification", label: "Identification" },
  { value: "business_registration", label: "Business registration" },
  { value: "supplier_quotation", label: "Supplier quotation" },
  { value: "asset_specification", label: "Asset specification" },
  { value: "business_plan", label: "Business plan" },
  { value: "financial_statement", label: "Financial statement" },
  { value: "agreement", label: "Agreement" },
  { value: "supporting", label: "Supporting document" },
  { value: "other", label: "Other" },
];

const field = "mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm dark:border-slate-700 dark:bg-slate-900";
const label = "text-xs font-medium text-slate-600";

export const FinancingApplicationWizardPage: React.FC = () => {
  const navigate = useNavigate();
  const { id } = useParams<{ id: string }>();
  const user = useAuthStore((state) => state.user);
  const branches = useBranchStore((state) => state.branches);
  const basePath = user?.role === "staff" ? "/staff" : "/admin";

  const [step, setStep] = useState(0);
  const [applicationId, setApplicationId] = useState<string | null>(id || null);
  const [existing, setExisting] = useState<FinancingApplication | null>(null);
  const [customers, setCustomers] = useState<any[]>([]);
  const [staff, setStaff] = useState<any[]>([]);
  const [guarantors, setGuarantors] = useState<any[]>([]);
  const [collaterals, setCollaterals] = useState<any[]>([]);
  const [linkedGuarantors, setLinkedGuarantors] = useState<string[]>([]);
  const [linkedCollaterals, setLinkedCollaterals] = useState<string[]>([]);
  const [documents, setDocuments] = useState<any[]>([]);
  const [currencies, setCurrencies] = useState<string[]>(["USD"]);
  const [enabledProducts, setEnabledProducts] = useState<FinancingProduct[]>(["murabaha", "ijara", "musharaka"]);
  const [saving, setSaving] = useState(false);

  const [form, setForm] = useState<Record<string, string>>({
    branch_id: "",
    customer_id: "",
    product: "",
    requested_amount: "",
    currency_code: "",
    assigned_officer_id: "",
  });
  const [payload, setPayload] = useState<Record<string, string>>({});
  const [assessment, setAssessment] = useState<Record<string, string>>({});
  const [docType, setDocType] = useState("identification");
  const [docFile, setDocFile] = useState<File | null>(null);

  const set = (key: string, value: string) => setForm((c) => ({ ...c, [key]: value }));
  const setPayloadField = (key: string, value: string) => setPayload((c) => ({ ...c, [key]: value }));
  const setAssessmentField = (key: string, value: string) => setAssessment((c) => ({ ...c, [key]: value }));

  const detailPath = applicationId ? `${basePath}/financing-applications/${applicationId}` : `${basePath}/financing-applications`;

  useEffect(() => {
    void api.customers.list().then((r) => setCustomers(r.data || [])).catch(() => setCustomers([]));
    void api.staff.list().then((r) => setStaff(r.data || [])).catch(() => setStaff([]));
    void api.guarantors.list({ per_page: 100 }).then((r) => setGuarantors(r.data || [])).catch(() => setGuarantors([]));
    void api.organizations.current().then((r) => {
      const data = r.data || {};
      const supported = [...(data.supported_currencies || []), data.primary_currency].filter(Boolean).map((c: string) => c.toUpperCase());
      const list = supported.length ? [...new Set(supported)] : ["USD"];
      setCurrencies(list);
      setForm((c) => (c.currency_code ? c : { ...c, currency_code: list[0] }));
      const policy = data.settings?.financing_products?.products || {};
      const enabled = PRODUCTS.map((p) => p.value).filter((p) => (policy[p]?.enabled ?? true) === true);
      setEnabledProducts(enabled.length ? enabled : ["murabaha", "ijara", "musharaka"]);
    }).catch(() => setCurrencies(["USD"]));
  }, []);

  useEffect(() => {
    if (!id) return;
    void api.financingApplications.get(id).then((r) => {
      const app = r.data;
      setExisting(app);
      setApplicationId(app.id);
      setForm({
        branch_id: app.branchId,
        customer_id: app.customerId,
        product: app.product,
        requested_amount: app.requestedAmount,
        currency_code: app.currencyCode,
        assigned_officer_id: app.assignedOfficerId || "",
      });
      setPayload(Object.fromEntries(Object.entries(app.productPayload || {}).map(([k, v]) => [k, String(v ?? "")])));
      setAssessment(Object.fromEntries(Object.entries(app.assessment || {}).map(([k, v]) => [k, String(v ?? "")])));
      setLinkedGuarantors((app.guarantors || []).map((l) => l.guarantorId));
      setLinkedCollaterals((app.collaterals || []).map((l) => l.collateralAssetId));
      setDocuments(app.documents || []);
    }).catch((reason) => toast.error(reason instanceof Error ? reason.message : "Could not load the application."));
  }, [id]);

  useEffect(() => {
    if (!form.customer_id) { setCollaterals([]); return; }
    void api.collaterals.list({ customer_id: form.customer_id, status: "available", per_page: 100 })
      .then((r) => setCollaterals(r.data || []))
      .catch(() => setCollaterals([]));
  }, [form.customer_id]);

  const selectedCustomer = useMemo(() => customers.find((c) => String(c.id) === form.customer_id), [customers, form.customer_id]);

  const payloadBody = useCallback(() => {
    const out: Record<string, unknown> = {};
    Object.entries(payload).forEach(([k, v]) => {
      if (v === "") return;
      out[k] = ["quantity", "lease_duration_months"].includes(k) ? Number(v) :
        ["estimated_purchase_cost", "estimated_acquisition_cost", "existing_valuation", "total_capital_requirement", "applicant_contribution", "requested_contribution", "ownership_percent", "profit_share_percent"].includes(k) ? Number(v) : v;
    });
    return out;
  }, [payload]);

  const assessmentBody = useCallback(() => {
    const out: Record<string, unknown> = {};
    Object.entries(assessment).forEach(([k, v]) => {
      if (v === "") return;
      out[k] = k === "affordability_notes" || k === "risk_notes" ? v : Number(v);
    });
    return out;
  }, [assessment]);

  const ensureDraft = useCallback(async (): Promise<string | null> => {
    const body = {
      branch_id: form.branch_id ? Number(form.branch_id) : undefined,
      customer_id: form.customer_id ? Number(form.customer_id) : undefined,
      product: form.product || undefined,
      requested_amount: form.requested_amount || undefined,
      currency_code: form.currency_code || undefined,
      product_payload: payloadBody(),
      assessment: assessmentBody(),
      assigned_officer_id: form.assigned_officer_id ? Number(form.assigned_officer_id) : null,
    };
    try {
      const result = applicationId
        ? await api.financingApplications.update(applicationId, body)
        : await api.financingApplications.create(body as Record<string, unknown>);
      setApplicationId(result.data.id);
      setExisting(result.data);
      return result.data.id;
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Could not save the application.");
      return null;
    }
  }, [applicationId, form, payloadBody, assessmentBody]);

  const next = async () => {
    if (step === 0 && (!form.customer_id || !form.branch_id)) { toast.error("Select a customer and branch."); return; }
    if (step === 1 && !form.product) { toast.error("Select a financing product."); return; }
    if (step === 2 && !form.requested_amount) { toast.error("Enter the requested amount."); return; }
    if (step >= 4) {
      setSaving(true);
      const id = await ensureDraft();
      setSaving(false);
      if (!id) return;
    }
    setStep((s) => Math.min(s + 1, STEPS.length - 1));
  };

  const back = () => setStep((s) => Math.max(s - 1, 0));

  const saveDraft = async () => {
    setSaving(true);
    const id = await ensureDraft();
    setSaving(false);
    if (id) { toast.success("Draft saved."); navigate(detailPath); }
  };

  const submitApplication = async () => {
    setSaving(true);
    const id = await ensureDraft();
    if (!id) { setSaving(false); return; }
    try {
      await api.financingApplications.submit(id);
      toast.success("Application submitted for review.");
      navigate(detailPath);
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Could not submit the application.");
    } finally {
      setSaving(false);
    }
  };

  const attachGuarantor = async (guarantorId: string) => {
    const id = await ensureDraft();
    if (!id) return;
    try {
      await api.financingApplications.attachGuarantor(id, guarantorId);
      setLinkedGuarantors((c) => [...c, guarantorId]);
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Could not link the guarantor.");
    }
  };

  const detachGuarantor = async (guarantorId: string) => {
    const link = existing?.guarantors?.find((l) => l.guarantorId === guarantorId);
    if (link && applicationId) {
      try { await api.financingApplications.detachGuarantor(applicationId, link.id); } catch { /* draft-only removal may fail after submit */ }
    }
    setLinkedGuarantors((c) => c.filter((g) => g !== guarantorId));
  };

  const attachCollateral = async (assetId: string) => {
    const id = await ensureDraft();
    if (!id) return;
    try {
      await api.financingApplications.attachCollateral(id, assetId);
      setLinkedCollaterals((c) => [...c, assetId]);
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Could not link the collateral.");
    }
  };

  const detachCollateral = async (assetId: string) => {
    const link = existing?.collaterals?.find((l) => l.collateralAssetId === assetId);
    if (link && applicationId) {
      try { await api.financingApplications.detachCollateral(applicationId, link.id); } catch { /* draft-only removal may fail after submit */ }
    }
    setLinkedCollaterals((c) => c.filter((a) => a !== assetId));
  };

  const uploadDocument = async () => {
    if (!docFile || !applicationId) { toast.error("Choose a file first."); return; }
    setSaving(true);
    try {
      const result = await api.financingApplications.uploadDocument(applicationId, docType, docFile);
      setDocuments(result.data.documents || []);
      setDocFile(null);
      toast.success("Document uploaded.");
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Could not upload the document.");
    } finally {
      setSaving(false);
    }
  };

  const payloadFields: { key: string; label: string; type?: string }[] = useMemo(() => {
    switch (form.product) {
      case "murabaha": return [
        { key: "murabaha_category", label: "Murabaha category", type: "select:murabaha_category" },
        { key: "description", label: "Asset or inventory description" },
        { key: "quantity", label: "Quantity", type: "number" },
        { key: "supplier", label: "Supplier" },
        { key: "supplier_contact", label: "Supplier contact" },
        { key: "estimated_purchase_cost", label: "Estimated purchase cost", type: "number" },
        { key: "intended_use", label: "Intended business use" },
        { key: "supplier_quotation_ref", label: "Supplier quotation reference" },
      ];
      case "ijara": return [
        { key: "asset_description", label: "Requested asset" },
        { key: "asset_category", label: "Asset category" },
        { key: "supplier", label: "Supplier" },
        { key: "estimated_acquisition_cost", label: "Estimated acquisition cost", type: "number" },
        { key: "intended_use", label: "Intended use" },
        { key: "lease_duration_months", label: "Lease duration (months)", type: "number" },
        { key: "rental_frequency", label: "Rental frequency", type: "select:rental_frequency" },
        { key: "asset_location", label: "Asset location" },
      ];
      case "musharaka": return [
        { key: "investment_category", label: "Investment category", type: "select:investment_category" },
        { key: "business_name", label: "Business name" },
        { key: "business_sector", label: "Business sector" },
        { key: "business_description", label: "Business description" },
        { key: "business_location", label: "Business location" },
        { key: "business_plan_summary", label: "Business plan summary" },
        { key: "existing_valuation", label: "Existing business valuation", type: "number" },
        { key: "total_capital_requirement", label: "Total capital requirement", type: "number" },
        { key: "applicant_contribution", label: "Applicant contribution", type: "number" },
        { key: "requested_contribution", label: "Requested institutional contribution", type: "number" },
        { key: "ownership_percent", label: "Proposed ownership %", type: "number" },
        { key: "profit_share_percent", label: "Proposed profit share %", type: "number" },
        { key: "management_responsibilities", label: "Management responsibilities" },
      ];
      default: return [];
    }
  }, [form.product]);

  const renderPayloadField = (f: { key: string; label: string; type?: string }) => {
    if (f.type === "select:murabaha_category") return (
      <label key={f.key} className={label}>{f.label}<select value={payload[f.key] || ""} onChange={(e) => setPayloadField(f.key, e.target.value)} className={field}><option value="">Select</option><option value="asset">Asset</option><option value="inventory">Inventory</option></select></label>
    );
    if (f.type === "select:rental_frequency") return (
      <label key={f.key} className={label}>{f.label}<select value={payload[f.key] || ""} onChange={(e) => setPayloadField(f.key, e.target.value)} className={field}><option value="">Select</option><option value="weekly">Weekly</option><option value="biweekly">Biweekly</option><option value="monthly">Monthly</option></select></label>
    );
    if (f.type === "select:investment_category") return (
      <label key={f.key} className={label}>{f.label}<select value={payload[f.key] || ""} onChange={(e) => setPayloadField(f.key, e.target.value)} className={field}><option value="">Select</option><option value="existing_business">Existing business</option><option value="new_business">New business</option></select></label>
    );
    return (
      <label key={f.key} className={label}>{f.label}<Input type={f.type === "number" ? "number" : "text"} step="any" min="0" value={payload[f.key] || ""} onChange={(e) => setPayloadField(f.key, e.target.value)} className={field.replace("mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm dark:border-slate-700 dark:bg-slate-900", "")} /></label>
    );
  };

  return (
    <div className="space-y-5 p-4 sm:p-6">
      <header>
        <Button variant="ghost" size="sm" onClick={() => navigate(detailPath)}><ArrowLeft className="mr-1 h-4 w-4" /> {applicationId ? "Back to application" : "Back to applications"}</Button>
        <h1 className="mt-2 text-2xl font-extrabold text-slate-900 dark:text-white">{applicationId ? "Edit Application" : "New Financing Application"}</h1>
        <p className="mt-1 text-sm text-slate-600 dark:text-slate-300">Complete all steps, then save as draft or submit for review. Submission never approves or executes a contract.</p>
      </header>

      <div className="overflow-x-auto rounded-2xl border border-slate-200 bg-white px-4 py-4 dark:border-slate-800 dark:bg-slate-900">
        <ol className="flex w-full min-w-max items-start">
          {STEPS.map((name, index) => {
            const completed = index < step;
            const current = index === step;
            const StepIcon = STEP_ICONS[index];
            const reached = completed || current;
            const lineCls = `mt-[17px] h-0.5 flex-1`;
            return (
              <li key={name} aria-current={current ? "step" : undefined} className="flex flex-1 items-start">
                <div aria-hidden="true" className={`${lineCls} ${index === 0 ? "bg-transparent" : reached ? "bg-emerald-500" : "bg-slate-200 dark:bg-slate-700"}`} />
                <div className="flex w-[110px] shrink-0 flex-col items-center gap-1 text-center">
                  <div className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-full ${completed ? "bg-emerald-500 text-white" : current ? "bg-brand-700 text-white ring-4 ring-brand-100 dark:ring-brand-900/40" : "border border-slate-200 bg-slate-50 text-slate-400 dark:border-slate-700 dark:bg-slate-800"}`}>
                    {completed ? <Check className="h-4 w-4" /> : <StepIcon className="h-4 w-4" />}
                  </div>
                  <div>
                    <p className="text-[9px] font-semibold uppercase tracking-[0.12em] text-slate-400">Step {index + 1}</p>
                    <p className="mt-0.5 text-xs font-bold leading-4 text-slate-900 dark:text-white">{name}</p>
                    <p className={`mt-0.5 text-[10px] font-medium ${completed ? "text-emerald-600" : current ? "text-brand-700 dark:text-brand-300" : "text-slate-400"}`}>
                      {completed ? "Completed" : current ? "In Progress" : "Pending"}
                    </p>
                  </div>
                </div>
                <div aria-hidden="true" className={`${lineCls} ${index === STEPS.length - 1 ? "bg-transparent" : index < step ? "bg-emerald-500" : "bg-slate-200 dark:bg-slate-700"}`} />
              </li>
            );
          })}
        </ol>
      </div>

      <Card className="rounded-2xl shadow-none">
        <CardHeader><CardTitle className="text-base">{STEPS[step]}</CardTitle></CardHeader>
        <CardContent>
          {step === 0 && <div className="grid gap-4 sm:grid-cols-2">
            <label className={label}>Customer<select required value={form.customer_id} onChange={(e) => set("customer_id", e.target.value)} className={field}><option value="">Select customer</option>{customers.map((c) => <option key={c.id} value={c.id}>{c.name} ({c.customer_code || c.id})</option>)}</select></label>
            {user?.role === "admin" && <label className={label}>Branch<select required value={form.branch_id} onChange={(e) => set("branch_id", e.target.value)} className={field}><option value="">Select branch</option>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</select></label>}
            {user?.role !== "admin" && <label className={label}>Branch<span className="mt-1 block h-10 rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-500 dark:border-slate-700">{branches.find((b) => String(b.id) === String(user?.branchId))?.name || form.branch_id || "—"}</span></label>}
            <label className={label}>Assigned field officer<select value={form.assigned_officer_id} onChange={(e) => set("assigned_officer_id", e.target.value)} className={field}><option value="">Unassigned</option>{staff.map((s) => <option key={s.id} value={s.id}>{s.name} ({s.role})</option>)}</select></label>
            {selectedCustomer && <div className="rounded-xl border border-slate-200 p-4 text-sm dark:border-slate-700 sm:col-span-2">
              <p className="font-semibold">{selectedCustomer.name}</p>
              <p className="mt-1 text-slate-500">{selectedCustomer.phone} · {selectedCustomer.customer_type === "business" ? "Business" : "Individual"} · KYC: <Badge className={selectedCustomer.kyc_status === "verified" ? "bg-[#EBF9BB] text-[#0C0D19]" : "bg-amber-100 text-amber-900"}>{(selectedCustomer.kyc_status || "pending").replaceAll("_", " ")}</Badge></p>
              {selectedCustomer.kyc_status !== "verified" && <p className="mt-2 text-xs text-amber-700">This customer must complete KYC verification before the application can be submitted.</p>}
            </div>}
          </div>}

          {step === 1 && <div className="grid gap-4 sm:grid-cols-3">
            {PRODUCTS.filter((p) => enabledProducts.includes(p.value)).map((p) => (
              <button key={p.value} type="button" onClick={() => set("product", p.value)} className={`rounded-2xl border p-5 text-left transition ${form.product === p.value ? "border-[#0C0D19] bg-[#EBF9BB]/40 ring-1 ring-[#D2F55C]" : "border-slate-200 hover:border-slate-300 dark:border-slate-700"}`}>
                <p className="font-bold">{p.label}</p>
                <p className="mt-1 text-xs leading-5 text-slate-500">{p.description}</p>
              </button>
            ))}
            <label className={`${label} sm:col-span-3`}>Requested amount<input required type="number" min="0" step="0.01" value={form.requested_amount} onChange={(e) => set("requested_amount", e.target.value)} className={field} placeholder="0.00" /></label>
            <label className={`${label} sm:col-span-3`}>Currency<select value={form.currency_code} onChange={(e) => set("currency_code", e.target.value)} className={field}>{currencies.map((c) => <option key={c} value={c}>{c}</option>)}</select></label>
          </div>}

          {step === 2 && (form.product ? <div className="grid gap-4 sm:grid-cols-2">{payloadFields.map(renderPayloadField)}</div> : <p className="text-sm text-slate-500">Select a product first.</p>)}

          {step === 3 && <div className="grid gap-4 sm:grid-cols-2">
            {[
              ["monthly_income", "Monthly income"], ["monthly_expenses", "Monthly expenses"], ["existing_obligations", "Existing obligations"],
              ["business_revenue", "Business revenue"], ["business_expenses", "Business expenses"],
            ].map(([key, text]) => <label key={key} className={label}>{text}<Input type="number" min="0" step="any" value={assessment[key] || ""} onChange={(e) => setAssessmentField(key, e.target.value)} className={field} /></label>)}
            <label className={`${label} sm:col-span-2`}>Affordability notes<textarea rows={2} value={assessment.affordability_notes || ""} onChange={(e) => setAssessmentField("affordability_notes", e.target.value)} className={field} /></label>
            <label className={`${label} sm:col-span-2`}>Risk notes<textarea rows={2} value={assessment.risk_notes || ""} onChange={(e) => setAssessmentField("risk_notes", e.target.value)} className={field} /></label>
          </div>}

          {step === 4 && <div className="grid gap-6 lg:grid-cols-2">
            <div>
              <h3 className="text-sm font-bold">Guarantors</h3>
              <p className="mt-1 text-xs text-slate-500">Link existing guarantor records. They remain separate legal records and are not auto-approved.</p>
              <div className="mt-3 flex gap-2">
                <select id="guarantor-select" className={field}><option value="">Select guarantor</option>{guarantors.filter((g) => !linkedGuarantors.includes(String(g.id))).map((g) => <option key={g.id} value={g.id}>{g.full_name || g.name} ({g.reference || g.id})</option>)}</select>
                <Button variant="outline" onClick={() => { const el = document.getElementById("guarantor-select") as HTMLSelectElement; if (el.value) void attachGuarantor(el.value); }}>Link</Button>
              </div>
              <ul className="mt-3 space-y-2">{linkedGuarantors.map((gid) => { const g = guarantors.find((x) => String(x.id) === gid); return <li key={gid} className="flex items-center justify-between rounded-lg border border-slate-200 px-3 py-2 text-sm dark:border-slate-700"><span>{g?.full_name || g?.name || gid} <span className="text-xs text-slate-400">{g?.reference || ""}</span></span><Button variant="ghost" size="sm" onClick={() => void detachGuarantor(gid)}>Remove</Button></li>; })}</ul>
            </div>
            <div>
              <h3 className="text-sm font-bold">Collateral</h3>
              <p className="mt-1 text-xs text-slate-500">Link verified, unpledged assets owned by this customer.</p>
              <div className="mt-3 flex gap-2">
                <select id="collateral-select" className={field}><option value="">Select collateral</option>{collaterals.filter((c) => !linkedCollaterals.includes(String(c.id))).map((c) => <option key={c.id} value={c.id}>{c.name} ({c.reference})</option>)}</select>
                <Button variant="outline" onClick={() => { const el = document.getElementById("collateral-select") as HTMLSelectElement; if (el.value) void attachCollateral(el.value); }}>Link</Button>
              </div>
              {!form.customer_id && <p className="mt-2 text-xs text-slate-400">Select a customer to see their available collateral.</p>}
              <ul className="mt-3 space-y-2">{linkedCollaterals.map((cid) => { const c = collaterals.find((x) => String(x.id) === cid) || existing?.collaterals?.find((l) => l.collateralAssetId === cid)?.collateral; return <li key={cid} className="flex items-center justify-between rounded-lg border border-slate-200 px-3 py-2 text-sm dark:border-slate-700"><span>{c?.name || cid} <span className="text-xs text-slate-400">{c?.reference || ""}</span></span><Button variant="ghost" size="sm" onClick={() => void detachCollateral(cid)}>Remove</Button></li>; })}</ul>
            </div>
          </div>}

          {step === 5 && <div className="space-y-4">
            <div className="flex flex-wrap items-end gap-2">
              <label className={label}>Document type<select value={docType} onChange={(e) => setDocType(e.target.value)} className={field}>{DOCUMENT_TYPES.map((d) => <option key={d.value} value={d.value}>{d.label}</option>)}</select></label>
              <label className={label}>File<input type="file" accept=".jpg,.jpeg,.png,.webp,.pdf" onChange={(e) => setDocFile(e.target.files?.[0] || null)} className="mt-1 block text-sm" /></label>
              <Button variant="outline" disabled={!docFile || saving} onClick={() => void uploadDocument()}><Upload className="mr-1 h-4 w-4" /> Upload</Button>
            </div>
            <ul className="space-y-2">{documents.map((d) => <li key={d.id} className="flex items-center justify-between rounded-lg border border-slate-200 px-3 py-2 text-sm dark:border-slate-700"><span className="flex items-center gap-2"><FileText className="h-4 w-4 text-slate-400" />{d.name} <span className="text-xs text-slate-400">{d.documentType}</span></span><Button variant="ghost" size="sm" onClick={() => void api.financingApplications.downloadDocument(applicationId!, d.id, d.name).catch((r) => toast.error(r.message))}>Download</Button></li>)}</ul>
            {!documents.length && <p className="text-sm text-slate-500">No documents uploaded yet.</p>}
          </div>}

          {step === 6 && <div className="space-y-4 text-sm">
            <div className="grid gap-3 sm:grid-cols-2">
              <div className="rounded-xl border border-slate-200 p-4 dark:border-slate-700"><p className="text-xs text-slate-500">Customer</p><p className="font-semibold">{selectedCustomer?.name || existing?.customer?.name || "—"}</p></div>
              <div className="rounded-xl border border-slate-200 p-4 dark:border-slate-700"><p className="text-xs text-slate-500">Product</p><p className="font-semibold capitalize">{form.product || "—"}</p></div>
              <div className="rounded-xl border border-slate-200 p-4 dark:border-slate-700"><p className="text-xs text-slate-500">Requested amount</p><p className="font-semibold">{form.currency_code} {form.requested_amount || "—"}</p></div>
              <div className="rounded-xl border border-slate-200 p-4 dark:border-slate-700"><p className="text-xs text-slate-500">Documents / Guarantors / Collateral</p><p className="font-semibold">{documents.length} / {linkedGuarantors.length} / {linkedCollaterals.length}</p></div>
            </div>
            <div className="rounded-xl border border-slate-200 p-4 dark:border-slate-700">
              <p className="text-xs font-semibold uppercase text-slate-500">Product details</p>
              <dl className="mt-2 grid gap-2 sm:grid-cols-2">{payloadFields.map((f) => <div key={f.key}><dt className="text-xs text-slate-400">{f.label}</dt><dd className="font-medium">{String(payload[f.key] || "—")}</dd></div>)}</dl>
            </div>
            <p className="rounded-xl bg-amber-50 px-4 py-3 text-xs text-amber-800 dark:bg-amber-950/40">Submitting sends the application to the review queue. It does not approve the application, purchase assets, create a contract or post financial transactions.</p>
          </div>}
        </CardContent>
      </Card>

      <div className="flex flex-wrap items-center justify-between gap-3">
        <Button variant="outline" disabled={step === 0 || saving} onClick={back}><ArrowLeft className="mr-1 h-4 w-4" /> Back</Button>
        <div className="flex gap-2">
          <Button variant="outline" disabled={saving} onClick={() => void saveDraft()}>Save draft</Button>
          {step < STEPS.length - 1
            ? <Button className="bg-[#D2F55C] text-[#0C0D19] hover:bg-[#C6E643]" disabled={saving} onClick={() => void next()}>Next <ArrowRight className="ml-1 h-4 w-4" /></Button>
            : <Button className="bg-[#0C0D19] text-white hover:bg-slate-800" disabled={saving} onClick={() => void submitApplication()}>Submit application</Button>}
        </div>
      </div>
    </div>
  );
};
