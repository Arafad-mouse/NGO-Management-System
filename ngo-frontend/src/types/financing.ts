export type FinancingProduct = "murabaha" | "ijara" | "musharaka";

export type FinancingApplicationStatus =
  | "draft"
  | "submitted"
  | "under_review"
  | "returned_for_correction"
  | "resubmitted"
  | "approved"
  | "rejected"
  | "cancelled";

export interface FinancingApplicationDocument {
  id: string;
  documentType: string;
  name: string;
  mimeType: string;
  sizeBytes: number;
  uploadedBy?: string | null;
  createdAt?: string | null;
}

export interface FinancingApplicationGuarantorLink {
  id: string;
  guarantorId: string;
  status: string;
  reviewNotes?: string | null;
  reviewedAt?: string | null;
  guarantor?: {
    id: string;
    reference: string;
    name: string;
    phone: string;
    status: string;
  } | null;
}

export interface FinancingApplicationCollateralLink {
  id: string;
  collateralAssetId: string;
  status: string;
  reviewNotes?: string | null;
  reviewedAt?: string | null;
  collateral?: {
    id: string;
    reference: string;
    name: string;
    category: string;
    status: string;
    assessedValue: string | null;
    currencyCode: string;
  } | null;
}

export interface FinancingApplication {
  id: string;
  reference: string;
  branchId: string;
  customerId: string;
  product: FinancingProduct;
  customerType: string;
  requestedAmount: string;
  currencyCode: string;
  productPayload: Record<string, unknown>;
  assessment: Record<string, unknown>;
  status: FinancingApplicationStatus;
  decisionReason?: string | null;
  submittedAt?: string | null;
  reviewedAt?: string | null;
  decidedAt?: string | null;
  assignedOfficerId?: string | null;
  createdBy?: string | null;
  documentsCount?: number | null;
  guarantorsCount?: number | null;
  collateralsCount?: number | null;
  customer?: {
    id: string;
    reference: string;
    name: string;
    phone: string;
    customerType?: string;
    kycStatus?: string;
    nid?: string | null;
    address?: string | null;
  };
  branch?: { id: string; name: string };
  assignedOfficer?: { id: string; name: string } | null;
  creator?: { id: string; name: string } | null;
  submitter?: { id: string; name: string } | null;
  documents?: FinancingApplicationDocument[];
  guarantors?: FinancingApplicationGuarantorLink[];
  collaterals?: FinancingApplicationCollateralLink[];
  activity?: { id: string; action: string; actor: string | null; occurredAt: string | null }[];
}

export interface FinancingApplicationSummary {
  total: number;
  byStatus: Record<string, number>;
  activePipeline: number;
  awaitingApproval: number;
  underReview: number;
}
