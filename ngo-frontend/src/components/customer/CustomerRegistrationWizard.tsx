import { createContext, useContext, useEffect, useMemo, useState } from "react";
import type { ReactNode } from "react";
import { api } from "@/lib/api";
import { useBranchStore, useStaffStore } from "@/store";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { toast } from "@/components/ui/toast-system";
import {
  Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle,
} from "@/components/ui/dialog";

type Guarantor = {
  fullName: string;
  relationship: string;
  phone: string;
  alternativePhone: string;
  identificationType: string;
  identificationNumber: string;
  address: string;
  occupation: string;
  businessName: string;
  monthlyIncome: string;
  financialCapacity: string;
  coverageAmount: string;
  consent: boolean;
  id?: number | string;
  verificationStatus?: string;
};

type RegistrationPayload = {
  personal: Record<string, string>;
  address: Record<string, string>;
  identity: Record<string, string>;
  financial: Record<string, string>;
  guarantors: Guarantor[];
  consent: { accurate: boolean; dataProcessing: boolean; signatureName: string };
  branchId: string;
  staffId: string;
};

const emptyGuarantor = (): Guarantor => ({
  fullName: "", relationship: "", phone: "+252", alternativePhone: "",
  identificationType: "other", identificationNumber: "", address: "",
  occupation: "", businessName: "", monthlyIncome: "", financialCapacity: "",
  coverageAmount: "", consent: false,
});

const emptyPayload = (): RegistrationPayload => ({
  personal: {
    firstName: "", middleName: "", lastName: "", fullName: "", somaliName: "",
    gender: "", dateOfBirth: "", maritalStatus: "", nationality: "Somali",
    phone: "+252", alternatePhone: "", email: "",
  },
  address: {
    country: "Somalia", region: "", district: "",
    street: "", houseNumber: "",
  },
  identity: {
    type: "", number: "", issueDate: "", expiryDate: "", authority: "",
    alternativeMethod: "",
  },
  financial: {
    customerType: "individual", employmentStatus: "", occupation: "", employerName: "",
    businessName: "", businessType: "", businessSector: "", registrationStatus: "", registrationNumber: "",
    businessAddress: "", yearsInOperation: "", businessPhone: "", businessEmail: "", incomeSource: "", monthlyIncome: "",
    additionalIncome: "", incomeFrequency: "Monthly", monthlyExpenses: "",
    obligations: "", purpose: "", requestedAmount: "", product: "",
    repaymentFrequency: "monthly", branchName: "",
  },
  guarantors: [],
  consent: { accurate: false, dataProcessing: false, signatureName: "" },
  branchId: "", staffId: "",
});

const steps = ["Personal", "Address & ID", "Financial", "Guarantors", "Review"];
const translatedSteps = ["Xogta Qofka", "Cinwaan & Aqoonsi", "Xogta Dhaqaale", "Damiin", "Dib-u-eegis"];
const somaliLabels: Record<string, string> = {
  "First Name *": "Magaca Koowaad *", "Middle Name": "Magaca Dhexe", "Last Name *": "Magaca Qoyska *",
  "Full Name in Somali": "Magaca oo Soomaali ah", Gender: "Jinsi", "Date of Birth": "Taariikhda Dhalashada",
  "Marital Status": "Xaaladda Guurka", Nationality: "Dhalashada", "Primary Phone *": "Telefoonka Koowaad *",
  "Alternative Phone": "Telefoon Kale", "Email Address": "Cinwaanka Iimaylka", "Profile Photograph": "Sawirka Qofka",
  "Country *": "Dalka *", "Region *": "Gobolka *", "District *": "Degmada *",
  "Village / Street": "Tuulo / Waddo", "House Number": "Lambarka Guriga",
  "Identification Type": "Nooca Aqoonsiga",
  "Identification Number": "Lambarka Aqoonsiga", "Issue Date": "Taariikhda Bixinta", "Expiry Date": "Taariikhda Dhicitaanka",
  "Issuing Authority": "Hay'adda Bixisay", "Alternative Verification Method": "Hab Kale oo Xaqiijin",
  "Identity Document — Front": "Aqoonsiga — Hore", "Identity Document — Back": "Aqoonsiga — Gadaal",
  "Additional Verification Document": "Dukumenti Dheeraad ah",
  "Customer Type": "Nooca Macmiilka", "Employment Status": "Xaaladda Shaqada", "Occupation *": "Shaqada *",
  "Business Name": "Magaca Ganacsiga", "Business Type": "Nooca Ganacsiga", "Business Sector": "Qaybta Ganacsiga",
  "Business Registration Status": "Diiwaangelinta Ganacsiga", "Business Address": "Cinwaanka Ganacsiga",
  "Years in Operation": "Sannadaha Shaqada", "Primary Income Source": "Isha Dakhliga",
  "Monthly Income (USD)": "Dakhliga Bisha (USD)", "Additional Income (USD)": "Dakhli Dheeraad ah (USD)",
  "Income Frequency": "Joogtaynta Dakhliga", "Estimated Monthly Expenses (USD)": "Kharashka Bisha (USD)",
  "Existing Financial Obligations": "Waajibaadka Maaliyadeed", "Financing Purpose": "Ujeeddada Maalgelinta",
  "Requested Amount (USD)": "Qadarka La Codsaday (USD)", "Preferred Product": "Alaabta La Doorbiday",
  "Preferred Repayment": "Jadwalka Bixinta", "Preferred Branch": "Laanta La Doorbiday",
  "Responsible Field Officer": "Sarkaalka Mas'uulka ah", "Guarantor Identity Document": "Aqoonsiga Damiinka",
  "Employment Status *": "Xaaladda Shaqada *", "Employer Name": "Magaca Shaqadaha",
  "Registered Business Name *": "Magaca Ganacsiga Diiwaangashan *", "Business Type *": "Nooca Ganacsiga *",
  "Business Sector *": "Qaybta Ganacsiga *", "Business Registration Number": "Lambarka Diiwaangelinta",
  "Business Address *": "Cinwaanka Ganacsiga *", "Business Contact Phone": "Telefoonka Ganacsiga",
  "Business Email": "Iimaylka Ganacsiga", "Primary Business Income Source": "Isha Dakhliga Ganacsiga",
  "Average Monthly Revenue (USD)": "Dakhliga Bisha ee Celceliska (USD)",
  "Average Monthly Operating Expenses (USD)": "Kharashka Bisha ee Hawsha (USD)",
  "Existing Financial Obligations (USD)": "Waajibaadka Maaliyadeed (USD)",
  "Additional Monthly Income (USD)": "Dakhli Dheeraad ah ee Bisha (USD)",
  "Financing Purpose *": "Ujeeddada Maalgelinta *",
  "Requested Financing Amount (USD)": "Qadarka Maalgelinta La Codsaday (USD)",
  "Preferred Financing Product *": "Alaabta Maalgelinta La Doorbiday *",
  "Financial Evidence Documents": "Dukumentiyada Caddaynta Maaliyadeed",
};
const RegistrationLanguageContext = createContext<"en" | "so">("en");

function Field({
  label, children, optional = false,
}: { label: string; children: ReactNode; optional?: boolean }) {
  const language = useContext(RegistrationLanguageContext);
  return (
    <label className="block space-y-1.5 text-xs font-semibold text-slate-700 dark:text-slate-200">
      <span>{language === "so" ? (somaliLabels[label] || label) : label}{optional && <span className="ml-1 font-normal text-slate-400">{language === "so" ? "Ikhtiyaari" : "Optional"}</span>}</span>
      {children}
    </label>
  );
}

export function CustomerRegistrationWizard({ open, onClose }: { open: boolean; onClose: () => void }) {
  const { branches } = useBranchStore();
  const { staff } = useStaffStore();
  const [payload, setPayload] = useState(emptyPayload);
  const [files, setFiles] = useState<Record<string, File>>({});
  const [drafts, setDrafts] = useState<any[]>([]);
  const [registrationId, setRegistrationId] = useState<number | string | null>(null);
  const [reference, setReference] = useState("");
  const [step, setStep] = useState(0);
  const [language, setLanguage] = useState<"en" | "so">("en");
  const [busy, setBusy] = useState(false);
  const [errors, setErrors] = useState<string[]>([]);
  const [started, setStarted] = useState(false);

  useEffect(() => {
    if (open) {
      api.customerRegistrations.list().then((response) => {
        setDrafts((response.data || []).filter((draft: any) => ["draft", "requires_additional_information"].includes(draft.status)));
      }).catch(() => setDrafts([]));
    }
  }, [open]);

  const withDefaults = (current: RegistrationPayload): RegistrationPayload => {
    const branchId = branches.some((branch) => String(branch.id) === current.branchId) ? current.branchId : String(branches[0]?.id || "");
    const staffId = staff.some((member) => String(member.id) === current.staffId)
      ? current.staffId
      : String(staff.find((member) => String(member.branchId) === branchId)?.id || staff[0]?.id || "");
    return { ...current, branchId, staffId };
  };

  useEffect(() => {
    setPayload(withDefaults);
  }, [branches, staff]);

  const fullName = useMemo(
    () => [payload.personal.firstName, payload.personal.middleName, payload.personal.lastName].filter(Boolean).join(" ").trim(),
    [payload.personal.firstName, payload.personal.middleName, payload.personal.lastName],
  );
  const stepNames = language === "en" ? steps : translatedSteps;
  const update = (section: "personal" | "address" | "identity" | "financial", key: string, value: string) => {
    setPayload((current) => ({ ...current, [section]: { ...current[section], [key]: value } }));
  };
  const setFile = (key: string, file?: File) => {
    setFiles((current) => {
      const next = { ...current };
      if (file) next[key] = file;
      else delete next[key];
      return next;
    });
  };
  const beginNew = () => {
    setPayload(withDefaults(emptyPayload()));
    setFiles({});
    setRegistrationId(null);
    setReference("");
    setStep(0);
    setStarted(true);
  };
  const resume = async (draft: any) => {
    try {
      const response = await api.customerRegistrations.get(draft.id);
      setPayload(withDefaults(response.data.payload));
      setRegistrationId(draft.id);
      setReference(draft.registration_code);
      setStarted(true);
    } catch (error) {
      setErrors([error instanceof Error ? error.message : "Could not load this draft."]);
    }
  };

  const save = async () => {
    const data = {
      ...payload,
      personal: {
        ...payload.personal,
        fullName,
        phone: payload.personal.phone.replace(/[\s()-]/g, ""),
        alternatePhone: payload.personal.alternatePhone.replace(/[\s()-]/g, ""),
      },
      guarantors: payload.guarantors.map((guarantor) => ({
        ...guarantor,
        phone: guarantor.phone.replace(/[\s()-]/g, ""),
        alternativePhone: guarantor.alternativePhone.replace(/[\s()-]/g, ""),
      })),
      financial: {
        ...payload.financial,
        branchName: branches.find((branch) => String(branch.id) === payload.branchId)?.name || "",
      },
    };
    const response = registrationId
      ? await api.customerRegistrations.update(registrationId, data)
      : await api.customerRegistrations.create(data);
    const record = response.data;
    setRegistrationId(record.id);
    setReference(record.registration_code);
    for (const [key, file] of Object.entries(files)) {
      await api.customerRegistrations.uploadDocument(record.id, key, file);
    }
    setFiles({});
    return record;
  };

  const saveDraft = async () => {
    setBusy(true);
    setErrors([]);
    try {
      await save();
      toast.success("Draft saved", "Resume this registration from the draft list.");
    } catch (error) {
      setErrors([error instanceof Error ? error.message : "Could not save draft."]);
    } finally {
      setBusy(false);
    }
  };

  const submit = async () => {
    if (!validateStep()) return;
    setBusy(true);
    setErrors([]);
    try {
      const record = await save();
      await api.customerRegistrations.submit(record.id);
      toast.success("Submitted for KYC verification", "No financing or savings account was opened.");
      close();
    } catch (error) {
      setErrors([error instanceof Error ? error.message : "Could not submit registration."]);
    } finally {
      setBusy(false);
    }
  };

  const validateStep = () => {
    const issues: string[] = [];
    if (step === 0) {
      if (!fullName || fullName.length < 3) issues.push("Enter the applicant's first and last name.");
      if (!/^\+\d{7,15}$/.test(payload.personal.phone.replace(/[\s()-]/g, ""))) issues.push("Enter a valid international phone number, including +252.");
    }
    if (step === 1) {
      if (!payload.address.country || !payload.address.region || !payload.address.district) issues.push("Country, region and district are required.");
      if (!payload.identity.number && !payload.identity.alternativeMethod) issues.push("Enter an identification number or choose an alternative verification method.");
    }
    if (step === 2) {
      if (payload.financial.customerType === "business") {
        if (!payload.financial.businessName || !payload.financial.businessType || !payload.financial.businessSector || !payload.financial.businessAddress) {
          issues.push("Business name, type, sector and address are required.");
        }
      } else if (!payload.financial.employmentStatus || !payload.financial.occupation) {
        issues.push("Employment status and occupation are required.");
      }
      if (!payload.financial.purpose || !payload.financial.product) {
        issues.push("Select a financing purpose and preferred product.");
      }
    }
    if (step === 3 && payload.guarantors.some((guarantor) => guarantor.fullName && !guarantor.consent)) {
      issues.push("Record consent for each guarantor before continuing.");
    }
    if (step === 4 && (!payload.consent.accurate || !payload.consent.dataProcessing)) {
      issues.push("Confirm the declaration and personal data consent before submission.");
    }
    setErrors(issues);
    return issues.length === 0;
  };

  const individualOnlyFields = ["employmentStatus", "occupation", "employerName", "incomeFrequency"];
  const businessOnlyFields = ["businessName", "businessType", "businessSector", "registrationStatus", "registrationNumber", "businessAddress", "yearsInOperation", "businessPhone", "businessEmail"];

  const changeCustomerType = (next: string) => {
    const staleKeys = (next === "business" ? individualOnlyFields : businessOnlyFields)
      .filter((key) => payload.financial[key]);
    if (staleKeys.length && !window.confirm(`Switching customer type will clear the ${next === "business" ? "individual" : "business"} fields you entered. Continue?`)) {
      return;
    }
    setPayload((current) => {
      const financial = { ...current.financial, customerType: next };
      staleKeys.forEach((key) => { financial[key as keyof typeof financial] = ""; });
      return { ...current, financial };
    });
  };

  const close = () => {
    setStarted(false);
    setStep(0);
    setErrors([]);
    setPayload(emptyPayload());
    setFiles({});
    setRegistrationId(null);
    setReference("");
    onClose();
  };

  const input = (
    section: "personal" | "address" | "identity" | "financial",
    key: string,
    label: string,
    options: { type?: string; optional?: boolean; placeholder?: string } = {},
  ) => (
    <Field label={label} optional={options.optional}>
      <Input
        type={options.type || "text"}
        value={payload[section][key] || ""}
        placeholder={options.placeholder}
        onChange={(event) => update(section, key, event.target.value)}
      />
    </Field>
  );

  const select = (
    section: "personal" | "address" | "identity" | "financial",
    key: string,
    label: string,
    choices: string[],
  ) => (
    <Field label={label}>
      <select
        value={payload[section][key] || ""}
        onChange={(event) => update(section, key, event.target.value)}
        className="h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900"
      >
        <option value="">Select…</option>
        {choices.map((choice) => <option key={choice} value={choice}>{choice}</option>)}
      </select>
    </Field>
  );

  const upload = (key: string, label: string) => (
    <Field label={label} optional>
      <Input type="file" accept=".jpg,.jpeg,.png,.pdf" onChange={(event) => setFile(key, event.target.files?.[0])} />
      <span className="block font-normal text-slate-500">{files[key]?.name || "PDF, JPG or PNG · max 10 MB"}</span>
    </Field>
  );

  return (
    <Dialog open={open} onOpenChange={(isOpen) => !isOpen && close()}>
      <RegistrationLanguageContext.Provider value={language}>
      <DialogContent className="max-h-[94vh] max-w-5xl overflow-y-auto p-0">
        <div className="border-b border-slate-200 px-5 py-5 sm:px-8 dark:border-slate-800">
          <DialogHeader>
            <div className="flex items-start justify-between gap-3 pr-8">
              <div>
                <DialogTitle>{language === "so" ? "Diiwaangeli Macmiil Cusub" : "Register New Customer"}</DialogTitle>
                <DialogDescription className="mt-2">
                  {reference ? `Registration reference ${reference}` : "Five steps · Save and resume any time"}
                </DialogDescription>
              </div>
              <Button type="button" size="sm" variant="outline" onClick={() => setLanguage(language === "en" ? "so" : "en")}>
                {language === "en" ? " Soomaali" : "English"}
              </Button>
            </div>
          </DialogHeader>
          {!started ? (
            <div className="mt-6 space-y-4">
              <p className="text-sm font-semibold">Start a registration or resume a saved draft.</p>
              {drafts.map((draft) => (
                <button key={draft.id} type="button" onClick={() => void resume(draft)} className="flex w-full justify-between rounded-xl border border-slate-200 p-4 text-left hover:border-brand-500 dark:border-slate-700">
                  <span>{draft.applicant_name || "Untitled draft"}</span>
                  <span className="text-xs text-slate-500">{draft.registration_code}</span>
                </button>
              ))}
              <Button onClick={beginNew}>Start New Registration</Button>
            </div>
          ) : (
            <>
              <nav aria-label="Registration progress" className="mt-6 grid grid-cols-5 gap-2">
                {stepNames.map((name, index) => (
                  <button key={name} type="button" onClick={() => index < step && setStep(index)} className="min-w-0 text-left">
                    <span className={`mb-2 block h-1 rounded-full ${index <= step ? "bg-brand-700" : "bg-slate-200 dark:bg-slate-700"}`} />
                    <span className={`text-[10px] font-semibold sm:text-xs ${index === step ? "text-brand-800" : "text-slate-500"}`}>{String(index + 1).padStart(2, "0")} {name}</span>
                  </button>
                ))}
              </nav>
            </>
          )}
        </div>

        {started && (
          <>
            <div className="space-y-5 px-5 py-6 sm:px-8">
              {step === 0 && (
                <>
                  <h3 className="text-sm font-bold">01 — Personal Information</h3>
                  <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    {input("personal", "firstName", "First Name *")}
                    {input("personal", "middleName", "Middle Name", { optional: true })}
                    {input("personal", "lastName", "Last Name *")}
                    {input("personal", "somaliName", "Full Name in Somali", { optional: true })}
                    {select("personal", "gender", "Gender", ["Female", "Male"])}
                    {input("personal", "dateOfBirth", "Date of Birth", { type: "date", optional: true })}
                    {select("personal", "maritalStatus", "Marital Status", ["Single", "Married", "Divorced", "Widowed"])}
                    {input("personal", "nationality", "Nationality")}
                    {input("personal", "phone", "Primary Phone *", { placeholder: "+252" })}
                    {input("personal", "alternatePhone", "Alternative Phone", { optional: true })}
                    {input("personal", "email", "Email Address", { type: "email", optional: true })}
                    {upload("profilePhoto", "Profile Photograph")}
                  </div>
                </>
              )}
              {step === 1 && (
                <>
                  <h3 className="text-sm font-bold">02 — Address & Identity Verification</h3>
                  <p className="inline-flex rounded-full bg-amber-50 px-3 py-1 text-xs font-semibold text-amber-800">Verification status: Not submitted</p>
                  <p className="text-xs text-slate-500">Enter local administrative areas as used by the institution; fields remain editable for areas not listed.</p>
                  <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    {select("address", "country", "Country *", ["Somalia", "Somaliland"])}
                    {input("address", "region", "Region *", { placeholder: "e.g. Maroodi Jeex" })}
                    {input("address", "district", "District *", { placeholder: "e.g. Hargeisa" })}
                    {input("address", "street", "Village / Street", { optional: true })}
                    {input("address", "houseNumber", "House Number", { optional: true })}
                    {select("identity", "type", "Identification Type", ["National ID", "Passport"])}
                    {input("identity", "number", "Identification Number", { optional: true })}
                    {input("identity", "issueDate", "Issue Date", { type: "date", optional: true })}
                    {input("identity", "expiryDate", "Expiry Date", { type: "date", optional: true })}
                    {input("identity", "authority", "Issuing Authority", { optional: true })}
                    {input("identity", "alternativeMethod", "Alternative Verification Method", { optional: true })}
                    {upload("identityFront", "Identity Document — Front")}
                    {upload("identityBack", "Identity Document — Back")}
                    {upload("additionalDocument", "Additional Verification Document")}
                  </div>
                </>
              )}
              {step === 2 && (
                <>
                  <h3 className="text-sm font-bold">03 — Financial Information</h3>
                  <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <Field label="Customer Type">
                      <select
                        value={payload.financial.customerType}
                        onChange={(event) => changeCustomerType(event.target.value)}
                        className="h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900"
                      >
                        <option value="">Select…</option>
                        <option value="individual">Individual</option>
                        <option value="business">Business</option>
                      </select>
                    </Field>
                  </div>
                  <h4 className="pt-2 text-xs font-bold uppercase tracking-wide text-slate-500">
                    {payload.financial.customerType === "business" ? "Business Financial Information" : "Personal Financial Information"}
                  </h4>
                  <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    {payload.financial.customerType === "business" ? (
                      <>
                        {input("financial", "businessName", "Registered Business Name *")}
                        {select("financial", "businessType", "Business Type *", ["Sole Proprietorship", "Partnership", "Limited Company", "Cooperative", "Other"])}
                        {input("financial", "businessSector", "Business Sector *")}
                        {select("financial", "registrationStatus", "Business Registration Status", ["Registered", "Not Registered", "Registration Pending"])}
                        {payload.financial.registrationStatus !== "Not Registered" && payload.financial.registrationStatus !== "" &&
                          input("financial", "registrationNumber", "Business Registration Number", { optional: true })}
                        {input("financial", "businessAddress", "Business Address *")}
                        {input("financial", "yearsInOperation", "Years in Operation", { type: "number", optional: true })}
                        {input("financial", "businessPhone", "Business Contact Phone", { optional: true, placeholder: "+252" })}
                        {input("financial", "businessEmail", "Business Email", { type: "email", optional: true })}
                        {input("financial", "incomeSource", "Primary Business Income Source", { optional: true })}
                        {input("financial", "monthlyIncome", "Average Monthly Revenue (USD)", { type: "number", optional: true })}
                        {input("financial", "monthlyExpenses", "Average Monthly Operating Expenses (USD)", { type: "number", optional: true })}
                        {input("financial", "obligations", "Existing Financial Obligations (USD)", { optional: true })}
                        {input("financial", "additionalIncome", "Additional Income (USD)", { type: "number", optional: true })}
                        {upload("financialEvidence", "Financial Evidence Documents")}
                      </>
                    ) : (
                      <>
                        {select("financial", "employmentStatus", "Employment Status *", ["Employed", "Self-employed", "Unemployed", "Informal Employment", "Other"])}
                        {input("financial", "occupation", "Occupation *")}
                        {input("financial", "employerName", "Employer Name", { optional: true })}
                        {input("financial", "incomeSource", "Primary Income Source", { optional: true })}
                        {input("financial", "monthlyIncome", "Monthly Income (USD)", { type: "number", optional: true })}
                        {input("financial", "additionalIncome", "Additional Monthly Income (USD)", { type: "number", optional: true })}
                        {select("financial", "incomeFrequency", "Income Frequency", ["Daily", "Weekly", "Monthly", "Annually", "Irregular"])}
                        {input("financial", "monthlyExpenses", "Estimated Monthly Expenses (USD)", { type: "number", optional: true })}
                        {input("financial", "obligations", "Existing Financial Obligations (USD)", { optional: true })}
                      </>
                    )}
                  </div>
                  <h4 className="pt-2 text-xs font-bold uppercase tracking-wide text-slate-500">Financing Information</h4>
                  <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    {select("financial", "purpose", "Financing Purpose *", ["Business Expansion", "Inventory / Stock", "Equipment Purchase", "Agriculture", "Livestock", "Education", "Other"])}
                    {input("financial", "requestedAmount", "Requested Financing Amount (USD)", { type: "number", optional: true })}
                    {select("financial", "product", "Preferred Financing Product *", ["Murabaha", "Ijara", "Musharaka"])}
                    {payload.financial.product !== "Musharaka" &&
                      select("financial", "repaymentFrequency", "Preferred Repayment", ["weekly", "biweekly", "monthly"])}
                    <Field label="Preferred Branch">
                      <select value={payload.branchId} onChange={(event) => setPayload((current) => ({ ...current, branchId: event.target.value }))} className="h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900">
                        <option value="">Select branch</option>{branches.map((branch) => <option key={branch.id} value={branch.id}>{branch.name}</option>)}
                      </select>
                    </Field>
                    <Field label="Responsible Field Officer">
                      <select value={payload.staffId} onChange={(event) => setPayload((current) => ({ ...current, staffId: event.target.value }))} className="h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900">
                        <option value="">Select officer</option>{staff.map((member) => <option key={member.id} value={member.id}>{member.name}</option>)}
                      </select>
                    </Field>
                  </div>
                  <p className="text-xs text-slate-500">Submitted information is for assessment only. It does not approve financing.</p>
                </>
              )}
              {step === 3 && (
                <>
                  <div className="flex items-center justify-between">
                    <h3 className="text-sm font-bold">04 — Guarantor Information</h3>
                    <Button type="button" size="sm" variant="outline" onClick={() => setPayload((current) => ({ ...current, guarantors: [...current.guarantors, emptyGuarantor()] }))}>Add Guarantor</Button>
                  </div>
                  {payload.guarantors.map((guarantor, index) => (
                    <section key={index} className="space-y-4 rounded-xl border border-slate-200 p-4 dark:border-slate-700">
                      <div className="flex justify-between"><h4 className="font-semibold">Guarantor {index + 1} · {guarantor.verificationStatus || "pending_verification"}</h4><button type="button" className="text-xs text-rose-600" onClick={() => setPayload((current) => ({ ...current, guarantors: current.guarantors.filter((_, i) => i !== index) }))}>Remove</button></div>
                      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        {(["fullName", "relationship", "phone", "alternativePhone", "identificationType", "identificationNumber", "address", "occupation", "businessName", "monthlyIncome", "financialCapacity", "coverageAmount"] as const).map((key) => (
                          <Field key={key} label={key.replace(/([A-Z])/g, " $1").replace(/^./, (char) => char.toUpperCase())}>
                            <Input value={guarantor[key]} onChange={(event) => setPayload((current) => ({ ...current, guarantors: current.guarantors.map((item, i) => i === index ? { ...item, [key]: event.target.value } : item) }))} />
                          </Field>
                        ))}
                      </div>
                      <label className="flex items-center gap-2 text-xs"><input type="checkbox" checked={guarantor.consent} onChange={(event) => setPayload((current) => ({ ...current, guarantors: current.guarantors.map((item, i) => i === index ? { ...item, consent: event.target.checked } : item) }))} /> Guarantor consent recorded by field officer</label>
                      {upload(`guarantor${index}Document`, "Guarantor Identity Document")}
                    </section>
                  ))}
                  {payload.guarantors.length === 0 && <p className="text-sm text-slate-500">No guarantor added. You can continue and add one later if required.</p>}
                </>
              )}
              {step === 4 && (
                <>
                  <h3 className="text-sm font-bold">05 — Review & Consent</h3>
                  <div className="grid gap-4 sm:grid-cols-2">
                    <section className="rounded-xl bg-slate-50 p-4 dark:bg-slate-800"><h4 className="font-semibold">Personal & Address</h4><p className="mt-2 text-sm">{fullName || "Name not entered"} · {payload.personal.phone}</p><p className="text-sm text-slate-600">{[payload.address.district, payload.address.region, payload.address.country].filter(Boolean).join(", ")}</p><p className="mt-2 text-xs text-slate-500">{branches.find((branch) => String(branch.id) === payload.branchId)?.name || "Branch not selected"} · {staff.find((member) => String(member.id) === payload.staffId)?.name || "Field officer not selected"}</p></section>
                    <section className="rounded-xl bg-slate-50 p-4 dark:bg-slate-800"><h4 className="font-semibold">Identity</h4><p className="mt-2 text-sm">{!payload.identity.type || payload.identity.type === "none" ? payload.identity.alternativeMethod || "No document supplied" : `${payload.identity.type}: ${payload.identity.number || "number not entered"}`}</p></section>
                    <section className="rounded-xl bg-slate-50 p-4 dark:bg-slate-800"><h4 className="font-semibold">Financial Profile</h4><p className="mt-2 text-sm">{payload.financial.customerType === "business" ? payload.financial.businessName || "Business not entered" : payload.financial.occupation || "Occupation not entered"}</p><p className="text-sm text-slate-600">{payload.financial.purpose || "No financing purpose"} · {payload.financial.requestedAmount ? `$${payload.financial.requestedAmount}` : "No amount requested"}</p></section>
                    <section className="rounded-xl bg-slate-50 p-4 dark:bg-slate-800"><h4 className="font-semibold">Guarantors & Documents</h4><p className="mt-2 text-sm">{payload.guarantors.length} guarantor(s) · {Object.keys(files).length} pending upload(s)</p></section>
                  </div>
                  <div className="space-y-3 border-t border-slate-200 pt-4 dark:border-slate-700">
                    {(["accurate", "dataProcessing"] as const).map((key) => (
                      <label key={key} className="flex gap-2 text-sm"><input type="checkbox" checked={payload.consent[key]} onChange={(event) => setPayload((current) => ({ ...current, consent: { ...current.consent, [key]: event.target.checked } }))} />{key === "accurate" ? "I confirm the information is accurate." : "I consent to collection and verification of personal data."}</label>
                    ))}
                    <Field label="Customer / authorized representative signature name" optional>
                      <Input value={payload.consent.signatureName} onChange={(event) => setPayload((current) => ({ ...current, consent: { ...current.consent, signatureName: event.target.value } }))} />
                    </Field>
                  </div>
                </>
              )}
              {errors.length > 0 && <div role="alert" className="rounded-lg bg-rose-50 p-3 text-sm text-rose-700">{errors.map((error) => <p key={error}>{error}</p>)}</div>}
            </div>
            <footer className="sticky bottom-0 flex flex-col gap-2 border-t border-slate-200 bg-white px-5 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-8 dark:border-slate-800 dark:bg-slate-900">
              <div className="flex gap-2">
                <Button type="button" variant="outline" onClick={close}>Cancel</Button>
                <Button type="button" variant="outline" disabled={busy} onClick={saveDraft}>{busy ? "Saving…" : "Save as Draft"}</Button>
              </div>
              <div className="flex gap-2">
                <Button type="button" variant="outline" disabled={step === 0 || busy} onClick={() => setStep((current) => current - 1)}>Back</Button>
                {step < 4
                  ? <Button type="button" onClick={() => validateStep() && setStep((current) => current + 1)}>Continue</Button>
                  : <Button type="button" disabled={busy} onClick={submit}>{busy ? "Submitting…" : "Submit for KYC Verification"}</Button>}
              </div>
            </footer>
          </>
        )}
      </DialogContent>
      </RegistrationLanguageContext.Provider>
    </Dialog>
  );
}
