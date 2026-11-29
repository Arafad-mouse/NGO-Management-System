import React, { useEffect, useState } from "react";
import { api } from "@/lib/api";
import type { GuarantorProfile } from "@/types/guarantor";
import { useAuthStore, useBranchStore } from "@/store";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { toast } from "@/components/ui/toast-system";
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog";

const steps = ["Personal", "Contact & address", "Identity", "Financial assessment", "Review & consent"];
const stepsSo = ["Qofka", "Xiriir & cinwaan", "Aqoonsi", "Qiimeyn maaliyadeed", "Dib-u-eegis & oggolaansho"];
const labelsSo: Record<string, string> = {
  "Full name": "Magaca oo buuxa", "Full name in Somali": "Magaca oo Soomaali ah", Gender: "Jinsi",
  "Date of birth": "Taariikhda dhalashada", "Marital status": "Xaaladda guurka", Nationality: "Dhalashada",
  "Primary phone": "Telefoonka koowaad", "Alternative phone": "Telefoon kale", Email: "Iimayl",
  Country: "Dalka", Region: "Gobolka", District: "Degmada", Neighborhood: "Xaafadda",
  "Residential address": "Cinwaanka guriga", "Nearest landmark": "Meel u dhow", "Identification type": "Nooca aqoonsiga",
  "Identification number": "Lambarka aqoonsiga", "Issuing authority": "Hay'adda bixisay",
  "Issue date": "Taariikhda bixinta", "Expiry date": "Taariikhda dhicitaanka",
  "Alternative verification method": "Hab kale oo xaqiijin", Occupation: "Shaqada",
  "Employer or business": "Shaqo-bixiye ama ganacsi", "Business sector": "Qaybta ganacsiga",
  "Employment status": "Xaaladda shaqada", "Estimated monthly income": "Dakhliga bisha la qiyaasay",
  "Additional monthly income": "Dakhli dheeraad ah bishii", "Existing monthly obligations": "Waajibaadka bisha",
  "Currency code": "Lambarka lacagta",
};
const initialValues: Record<string, string> = {
  full_name: "", somali_name: "", gender: "", date_of_birth: "", marital_status: "", nationality: "Somali",
  phone: "+252", alternate_phone: "", email: "", country: "Somalia / Somaliland", region: "", district: "",
  neighborhood: "", address: "", landmark: "", identity_type: "", identity_number: "", identity_issuer: "",
  identity_issued_at: "", identity_expires_at: "", identity_alternative_method: "", occupation: "",
  employer_or_business: "", business_sector: "", employment_status: "", monthly_income: "",
  additional_income: "", existing_obligations: "", currency_code: "USD", branch_id: "",
  consent_method: "in_person", consent_version: "", consent_name: "",
};

type Props = {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  profile?: GuarantorProfile | null;
  onSaved: () => void;
};

const fieldGroups: Array<Array<{ key: string; label: string; type?: string; optional?: boolean }>> = [
  [
    { key: "full_name", label: "Full name" }, { key: "somali_name", label: "Full name in Somali", optional: true },
    { key: "gender", label: "Gender", optional: true }, { key: "date_of_birth", label: "Date of birth", type: "date", optional: true },
    { key: "marital_status", label: "Marital status", optional: true }, { key: "nationality", label: "Nationality" },
  ],
  [
    { key: "phone", label: "Primary phone" }, { key: "alternate_phone", label: "Alternative phone", optional: true },
    { key: "email", label: "Email", type: "email", optional: true }, { key: "country", label: "Country" },
    { key: "region", label: "Region" }, { key: "district", label: "District" },
    { key: "neighborhood", label: "Neighborhood", optional: true }, { key: "address", label: "Residential address" },
    { key: "landmark", label: "Nearest landmark", optional: true },
  ],
  [
    { key: "identity_type", label: "Identification type", optional: true },
    { key: "identity_number", label: "Identification number", optional: true },
    { key: "identity_issuer", label: "Issuing authority", optional: true },
    { key: "identity_issued_at", label: "Issue date", type: "date", optional: true },
    { key: "identity_expires_at", label: "Expiry date", type: "date", optional: true },
    { key: "identity_alternative_method", label: "Alternative verification method", optional: true },
  ],
  [
    { key: "occupation", label: "Occupation" }, { key: "employer_or_business", label: "Employer or business", optional: true },
    { key: "business_sector", label: "Business sector", optional: true }, { key: "employment_status", label: "Employment status", optional: true },
    { key: "monthly_income", label: "Estimated monthly income", type: "number" },
    { key: "additional_income", label: "Additional monthly income", type: "number", optional: true },
    { key: "existing_obligations", label: "Existing monthly obligations", type: "number", optional: true },
    { key: "currency_code", label: "Currency code" },
  ],
];

export function GuarantorRegistrationWizard({ open, onOpenChange, profile, onSaved }: Props) {
  const user = useAuthStore((state) => state.user);
  const branches = useBranchStore((state) => state.branches);
  const [values, setValues] = useState(initialValues);
  const [files, setFiles] = useState<Record<string, File | undefined>>({});
  const [profileId, setProfileId] = useState<string | null>(null);
  const [step, setStep] = useState(0);
  const [language, setLanguage] = useState<"en" | "so">("en");
  const [busy, setBusy] = useState(false);
  const [errors, setErrors] = useState<string[]>([]);

  useEffect(() => {
    if (!open) return;
    setStep(0);
    setErrors([]);
    if (!profile) {
      setProfileId(null);
      setValues({ ...initialValues, branch_id: user?.branchId || String(branches[0]?.id || "") });
      setFiles({});
      return;
    }
    const financial = profile.assessments?.[0]?.data || {};
    setProfileId(profile.id);
    setValues({
      ...initialValues,
      full_name: profile.fullName || "",
      somali_name: profile.somaliName || "",
      gender: profile.gender || "",
      date_of_birth: profile.dateOfBirth || "",
      marital_status: profile.maritalStatus || "",
      nationality: profile.nationality || "Somali",
      phone: profile.phone || "",
      alternate_phone: profile.alternatePhone || "",
      email: profile.email || "",
      country: profile.country || "Somalia / Somaliland",
      occupation: profile.occupation || "",
      employer_or_business: profile.employerOrBusiness || "",
      business_sector: profile.businessSector || "",
      employment_status: profile.employmentStatus || "",
      address: profile.address || "",
      neighborhood: profile.neighborhood || "",
      district: profile.district || "",
      region: profile.region || "",
      identity_type: profile.identityType || "",
      identity_issuer: profile.identityIssuer || "",
      identity_issued_at: profile.identityIssuedAt || "",
      identity_expires_at: profile.identityExpiresAt || "",
      identity_alternative_method: profile.identityAlternativeMethod || "",
      branch_id: profile.branchId || "",
      monthly_income: financial.monthly_income || "",
      additional_income: financial.additional_income || "",
      existing_obligations: financial.existing_obligations || "",
      currency_code: profile.assessments?.[0]?.currencyCode || initialValues.currency_code,
    });
    setFiles({});
  }, [open, profile, user?.branchId, branches]);

  const update = (key: string, value: string) => setValues((current) => ({ ...current, [key]: value }));
  const translate = (label: string) => language === "so" ? (labelsSo[label] || label) : label;
  const field = (key: string, label: string, type = "text", optional = false) => (
    <label key={key} className="block space-y-1.5 text-sm font-medium text-slate-700 dark:text-slate-200">
      <span>{label}{optional && <span className="ml-1 text-xs font-normal text-slate-400">Optional</span>}</span>
      <Input type={type} value={values[key] || ""} onChange={(event) => update(key, event.target.value)} />
    </label>
  );

  const save = async (): Promise<string> => {
    const profileData: Record<string, unknown> = {
      ...Object.fromEntries(Object.entries(values).filter(([key]) => ![
        "monthly_income", "additional_income", "existing_obligations", "currency_code",
        "consent_method", "consent_version", "consent_name", "consent_confirmed",
      ].includes(key))),
      branch_id: values.branch_id || user?.branchId,
      financial_assessment: {
        currency_code: values.currency_code,
        monthly_income: values.monthly_income,
        additional_income: values.additional_income || "0",
        existing_obligations: values.existing_obligations || "0",
      },
    };
    if (profileId && !values.identity_number.trim()) delete profileData.identity_number;
    const response = profileId
      ? await api.guarantors.update(profileId, profileData)
      : await api.guarantors.create(profileData);
    const id = String(response.data.id);
    setProfileId(id);
    for (const [documentType, file] of Object.entries(files)) {
      if (!file) continue;
      await api.guarantors.uploadDocument(id, documentType, file);
      setFiles((current) => ({ ...current, [documentType]: undefined }));
    }
    return id;
  };

  const saveDraft = async () => {
    setBusy(true);
    setErrors([]);
    try {
      await save();
      toast.success("Draft saved", "You can return to this profile from the directory.");
      onSaved();
    } catch (error) {
      setErrors([error instanceof Error ? error.message : "Could not save this draft."]);
    } finally {
      setBusy(false);
    }
  };

  const validateCurrentStep = () => {
    const requiredByStep: Record<number, string[]> = {
      0: ["full_name", "nationality"],
      1: ["phone", "country", "region", "district", "address"],
      2: [],
      3: ["occupation", "monthly_income", "currency_code"],
      4: ["consent_version", "consent_name"],
    };
    const missing = (requiredByStep[step] || []).filter((key) => !values[key]?.trim());
    const nextErrors = missing.map((key) => `${key.replaceAll("_", " ")} is required.`);
    if (step === 4 && !values.consent_confirmed) nextErrors.push("Record the guarantor's consent to identity and financial verification.");
    if (step === 1 && !/^\+\d{7,15}$/.test(values.phone.replace(/[\s()-]/g, ""))) nextErrors.push("Enter a valid international phone number, including +252.");
    setErrors(nextErrors);
    return nextErrors.length === 0;
  };

  const submit = async () => {
    if (!validateCurrentStep()) return;
    if (!values.identity_number && !values.identity_alternative_method) {
      setErrors(["Enter an identity number or an alternative verification method."]);
      setStep(2);
      return;
    }
    setBusy(true);
    setErrors([]);
    try {
      const id = await save();
      await api.guarantors.submit(id, {
        identity_alternative_method: values.identity_alternative_method || null,
        kyc_consent_confirmed: true,
        kyc_consent_method: values.consent_method,
        kyc_consent_version: values.consent_version,
        kyc_consent_name: values.consent_name,
      });
      toast.success("Submitted for verification", "The guarantor profile is not a guarantee commitment.");
      onSaved();
      onOpenChange(false);
    } catch (error) {
      setErrors([error instanceof Error ? error.message : "Could not submit this profile."]);
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open={open} onOpenChange={(next) => { if (!busy || next) onOpenChange(next); }}>
      <DialogContent className="max-h-[94vh] max-w-4xl overflow-y-auto p-0">
      <div className="border-b border-slate-100 p-5 sm:p-7 dark:border-slate-800">
          <div className="mb-3 flex justify-end"><Button type="button" variant="ghost" size="sm" aria-label="Change registration language" onClick={() => setLanguage((current) => current === "en" ? "so" : "en")}>{language === "en" ? "Soomaali" : "English"}</Button></div>
          <DialogHeader>
            <DialogTitle>{language === "so" ? "Diiwaangelinta Damiinka" : profile ? "Continue Guarantor Registration" : "Register Guarantor"}</DialogTitle>
            <DialogDescription className="mt-2">{language === "so" ? "Shan tallaabo · Xaqiijinta xogtu way ka duwan tahay ansixinta dammaanadda." : "Five steps · Profile verification is separate from guarantee approval."}</DialogDescription>
          </DialogHeader>
          <div className="mt-6 grid grid-cols-5 gap-2" aria-label={`Step ${step + 1} of 5: ${steps[step]}`}>
            {steps.map((name, index) => <button type="button" key={name} onClick={() => index < step && setStep(index)} aria-current={index === step ? "step" : undefined} className="min-w-0 text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-600">
              <span className={`mb-2 block h-1 rounded-full ${index <= step ? "bg-[#AFB7FF]" : "bg-slate-200 dark:bg-slate-700"}`} />
              <span className={`text-[10px] font-semibold sm:text-xs ${index === step ? "text-slate-900 dark:text-white" : "text-slate-500"}`}>{String(index + 1).padStart(2, "0")} {language === "so" ? stepsSo[index] : name}</span>
            </button>)}
          </div>
        </div>
        <div className="space-y-5 p-5 sm:p-7">
          {step < 4 && <div className="grid gap-4 sm:grid-cols-2">
            {fieldGroups[step]?.map(({ key, label, type, optional }) => field(key, translate(label), type, optional))}
            {step === 1 && user?.role === "admin" && <label className="block space-y-1.5 text-sm font-medium">Branch<select value={values.branch_id} onChange={(event) => update("branch_id", event.target.value)} className="h-10 w-full rounded-lg border border-slate-200 bg-white px-3 dark:border-slate-700 dark:bg-slate-900">{branches.map((branch) => <option key={branch.id} value={branch.id}>{branch.name}</option>)}</select></label>}
            {step === 0 && <label className="block space-y-1.5 text-sm font-medium text-slate-700 dark:text-slate-200">Profile photograph (optional)<Input type="file" accept=".jpg,.jpeg,.png,.webp" onChange={(event) => setFiles((current) => ({ ...current, profile_photo: event.target.files?.[0] }))} /></label>}
            {step === 2 && <>
              {(["identity_front", "identity_back", "income_evidence"] as const).map((kind) => <label key={kind} className="block space-y-1.5 text-sm font-medium text-slate-700 dark:text-slate-200">{kind.replaceAll("_", " ")} document (optional)<Input type="file" accept=".pdf,.jpg,.jpeg,.png,.webp" onChange={(event) => setFiles((current) => ({ ...current, [kind]: event.target.files?.[0] }))} /></label>)}
            </>}
          </div>}
          {step === 4 && <div className="space-y-5">
            <div className="grid gap-3 sm:grid-cols-2">
              {[
                ["Personal", [values.full_name, values.nationality].filter(Boolean).join(" · ")],
                ["Contact", [values.phone, values.email].filter(Boolean).join(" · ")],
                ["Address", [values.neighborhood, values.district, values.region, values.country].filter(Boolean).join(", ")],
                ["Identity", values.identity_type || values.identity_alternative_method || "No identity method supplied"],
                ["Financial assessment", `${values.currency_code} ${values.monthly_income || "—"} income · ${values.existing_obligations || "—"} obligations`],
              ].map(([title, detail]) => <div key={title as string} className="rounded-xl bg-[#F7F8F6] p-4"><h3 className="text-sm font-semibold">{title}</h3><p className="mt-2 break-words text-sm text-slate-600 dark:text-slate-300">{detail}</p></div>)}
            </div>
            <label className="block space-y-1.5 text-sm font-medium">{language === "so" ? "Nooca bayaanka oggolaanshaha" : "Consent statement version"}<Input value={values.consent_version} onChange={(event) => update("consent_version", event.target.value)} required /></label>
            <label className="block space-y-1.5 text-sm font-medium">{language === "so" ? "Magaca oggolaanshaha lagu diiwaangeliyey" : "Name recorded for consent"}<Input value={values.consent_name} onChange={(event) => update("consent_name", event.target.value)} required /></label>
            <label className="block space-y-1.5 text-sm font-medium">{language === "so" ? "Habka oggolaanshaha" : "Consent method"}<select value={values.consent_method} onChange={(event) => update("consent_method", event.target.value)} className="h-10 w-full rounded-lg border border-slate-200 bg-white px-3 dark:border-slate-700 dark:bg-slate-900"><option value="in_person">{language === "so" ? "Qof ahaan" : "In person"}</option><option value="digital">{language === "so" ? "Dijitaal" : "Digital"}</option><option value="written">{language === "so" ? "Qoraal" : "Written"}</option></select></label>
            {values.consent_method === "written" && <label className="block space-y-1.5 text-sm font-medium">Written consent evidence<Input required type="file" accept=".pdf,.jpg,.jpeg,.png" onChange={(event) => setFiles((current) => ({ ...current, kyc_consent: event.target.files?.[0] }))} /></label>}
            <label className="flex items-start gap-3 rounded-xl border border-slate-200 p-4 text-sm dark:border-slate-700"><input type="checkbox" checked={values.consent_confirmed === "true"} onChange={(event) => update("consent_confirmed", String(event.target.checked))} className="mt-1 h-4 w-4" /><span>{language === "so" ? "Damiinku wuxuu oggol yahay xaqiijinta aqoonsiga iyo xogta maaliyadeed. Oggolaanshahani ma ansixinayo dammaanad." : "Guarantor consents to identity and financial verification. This consent does not approve or activate a guarantee."}</span></label>
          </div>}
          {errors.length > 0 && <div role="alert" className="rounded-xl bg-rose-50 p-3 text-sm text-rose-800 dark:bg-rose-950/40 dark:text-rose-200">{errors.map((error) => <p key={error}>{error}</p>)}</div>}
        </div>
        <footer className="sticky bottom-0 flex flex-col gap-2 border-t border-slate-200 bg-white px-5 py-4 sm:flex-row sm:justify-between dark:border-slate-800 dark:bg-slate-900">
          <div className="flex gap-2"><Button type="button" variant="outline" disabled={busy} onClick={() => onOpenChange(false)}>{language === "so" ? "Jooji" : "Cancel"}</Button><Button type="button" variant="outline" disabled={busy} isLoading={busy} onClick={() => void saveDraft()}>{language === "so" ? "Kaydi qabyo" : "Save Draft"}</Button></div>
          <div className="flex gap-2"><Button type="button" variant="outline" disabled={step === 0 || busy} onClick={() => setStep((current) => current - 1)}>{language === "so" ? "Dib" : "Back"}</Button>{step < 4 ? <Button type="button" disabled={busy} onClick={() => validateCurrentStep() && setStep((current) => current + 1)}>{language === "so" ? "Sii wad" : "Continue"}</Button> : <Button type="button" disabled={busy} isLoading={busy} onClick={() => void submit()}>{language === "so" ? "U gudbi xaqiijin" : "Submit for Verification"}</Button>}</div>
        </footer>
      </DialogContent>
    </Dialog>
  );
}
