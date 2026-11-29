export type CollateralCategory = "vehicle" | "real_estate" | "machinery" | "valuable" | "other";

export type CollateralStatus =
  | "draft"
  | "pending_verification"
  | "available"
  | "pledged"
  | "under_review"
  | "released"
  | "rejected";

export interface CollateralDocument {
  id: string;
  documentType: string;
  name: string;
  mimeType: string;
  sizeBytes: number;
  createdAt?: string;
}

export interface CollateralValuation {
  id: string;
  version: number;
  currencyCode: string;
  estimatedValue: string | null;
  marketValue: string | null;
  assessedValue: string | null;
  valuationDate: string | null;
  valuatorName: string | null;
  valuatorReference: string | null;
  notes: string | null;
  status: string;
  reviewNotes: string | null;
  createdAt?: string;
}

export interface CollateralPledge {
  id: string;
  loanId: string | null;
  contractReference: string;
  contractType: string;
  financingAmount: string;
  collateralValue: string;
  ltvPercent: string | null;
  currencyCode: string;
  pledgedAt: string | null;
  status: string;
  releasedAt: string | null;
  releaseReason: string | null;
}

export interface CollateralAsset {
  id: string;
  reference: string;
  branchId: string;
  customerId: string;
  category: CollateralCategory;
  name: string;
  ownerName: string | null;
  estimatedValue: string | null;
  assessedValue: string | null;
  currencyCode: string;
  attributes: Record<string, unknown>;
  status: CollateralStatus;
  activePledgesCount?: number | null;
  submittedAt?: string | null;
  reviewNotes?: string | null;
  customer?: { id: string; reference: string; name: string; phone: string };
  documents?: CollateralDocument[];
  valuations?: CollateralValuation[];
  pledges?: CollateralPledge[];
  activity?: { id: string; action: string; actor: string | null; occurredAt: string | null }[];
}

export interface CollateralSummary {
  totalAssets: number;
  pendingVerification: number;
  availableAssets: number;
  pledgedAssets: number;
  releasedAssets: number;
  rejectedAssets: number;
  totalValueByCurrency: { currencyCode: string; amount: string }[];
  activePledges: number;
  ltvPolicyConfigured: boolean;
  maxLtvPercent: string | null;
}
