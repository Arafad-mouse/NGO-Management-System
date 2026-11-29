export type GuarantorStatus =
  | "draft"
  | "pending_verification"
  | "verified"
  | "rejected"
  | "requires_additional_information"
  | "inactive";

export type GuaranteeStatus =
  | "pending_approval"
  | "approved"
  | "active"
  | "released"
  | "expired"
  | "rejected"
  | "under_dispute";

export interface CurrencyExposure {
  currencyCode: string;
  amount: string;
}

export interface GuarantorDocument {
  id: string;
  documentType: string;
  name: string;
  mimeType: string;
  sizeBytes: number;
  status: "pending_review" | "verified" | "rejected";
  createdAt: string;
}

export interface GuarantorProfile {
  id: string;
  reference: string;
  branchId: string;
  fullName: string;
  somaliName?: string | null;
  phone: string;
  alternatePhone?: string | null;
  email?: string | null;
  gender?: string | null;
  dateOfBirth?: string | null;
  maritalStatus?: string | null;
  nationality?: string | null;
  country?: string | null;
  occupation?: string | null;
  employerOrBusiness?: string | null;
  businessSector?: string | null;
  employmentStatus?: string | null;
  address?: string | null;
  neighborhood?: string | null;
  landmark?: string | null;
  district?: string | null;
  region?: string | null;
  identityType?: string | null;
  identityNumberMasked?: string | null;
  identityIssuer?: string | null;
  identityIssuedAt?: string | null;
  identityExpiresAt?: string | null;
  identityAlternativeMethod?: string | null;
  status: GuarantorStatus;
  activeGuaranteesCount?: number;
  activeExposureByCurrency?: CurrencyExposure[];
  linkedCustomers?: Array<{ id: string; reference: string; name: string }>;
  documents?: GuarantorDocument[];
  activity?: Array<{ id: string; action: string; actor?: string; occurredAt: string; details?: string }>;
  assessments?: Array<{
    id: string;
    currencyCode: string;
    data: Record<string, string | null>;
    status: string;
    reviewNotes?: string | null;
    createdAt: string;
  }>;
}

export interface GuaranteeCommitment {
  id: string;
  reference: string;
  guarantorId: string;
  customerId: string;
  contractReference: string;
  contractType: string;
  relationship: string;
  proposedAmount: string;
  approvedAmount?: string | null;
  currencyCode: string;
  startDate: string;
  expiryDate?: string | null;
  conditions?: string | null;
  status: GuaranteeStatus;
  guarantor?: Pick<GuarantorProfile, "id" | "reference" | "fullName" | "phone" | "status">;
  customer?: { id: string; reference: string; name: string; phone: string };
  contract?: { status: string; originalAmount: string; outstanding: string; startDate?: string; endDate?: string };
  consents?: Array<{ termsVersion: string; method: string; consentedName: string; consentedAt: string }>;
  approvals?: Array<{ decision: string; approvedAmount?: string | null; notes?: string | null; reviewedAt: string }>;
  releases?: Array<{ reason: string; releasedAt: string }>;
}

export interface GuarantorSummary {
  registeredProfiles: number;
  pendingVerification: number;
  activeGuarantees: number;
  pendingGuarantees: number;
  activeExposureByCurrency: CurrencyExposure[];
  capacityPolicyConfigured: boolean;
  guaranteeExposureLimits?: CurrencyExposure[];
}
