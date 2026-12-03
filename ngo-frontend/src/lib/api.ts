// ============================================================
// NGO SYSTEM: RESTful API Client with Live/Demo Fallback
// ============================================================
import type { GuaranteeCommitment, GuarantorProfile, GuarantorSummary } from "@/types/guarantor";
import type { CollateralAsset, CollateralSummary } from "@/types/collateral";
import type { FinancingApplication, FinancingApplicationSummary } from "@/types/financing";

const API_BASE_URL = import.meta.env.VITE_API_URL || "http://localhost:8000/api/v1";

export interface ApiResponse<T = any> {
  success: boolean;
  message?: string;
  data: T;
  meta?: {
    currentPage?: number;
    lastPage?: number;
    total?: number;
  };
  code?: string;
}

class ApiError extends Error {
  code?: string;
  status: number;
  constructor(message: string, status: number, code?: string) {
    super(message);
    this.status = status;
    this.code = code;
  }
}

// Token storage helpers
export const getAuthToken = (): string | null => localStorage.getItem("ngo_token");
export const setAuthToken = (token: string): void => localStorage.setItem("ngo_token", token);
export const clearAuthToken = (): void => localStorage.removeItem("ngo_token");
let clerkTokenProvider: (() => Promise<string | null>) | null = null;
export const setClerkTokenProvider = (provider: (() => Promise<string | null>) | null): void => {
  clerkTokenProvider = provider;
};

export const getAccessToken = async (): Promise<string | null> =>
  (await clerkTokenProvider?.()) || getAuthToken();

// Mode storage (live vs demo)
export const getApiMode = (): "live" | "demo" => {
  return (localStorage.getItem("ngo_api_mode") as "live" | "demo") || "live";
};
export const setApiMode = (mode: "live" | "demo"): void => {
  localStorage.setItem("ngo_api_mode", mode);
};

// Generic fetch wrapper
async function request<T>(endpoint: string, options: RequestInit = {}): Promise<ApiResponse<T>> {
  // getToken() can hang on a stale Clerk session — bound it so callers don't wait forever
  const token = (await Promise.race([
    clerkTokenProvider?.() ?? Promise.resolve(null),
    new Promise<null>((resolve) => setTimeout(resolve, 6000)),
  ])) || getAuthToken();
  const headers: HeadersInit = {
    "Accept": "application/json",
    ...(options.headers || {}),
  };
  if (!(options.body instanceof FormData)) {
    (headers as Record<string, string>)["Content-Type"] = "application/json";
  }

  if (token) {
    (headers as Record<string, string>)["Authorization"] = `Bearer ${token}`;
  }

  const url = `${API_BASE_URL}${endpoint}`;

  try {
    const response = await fetch(url, {
      ...options,
      headers,
      signal: options.signal ?? AbortSignal.timeout(20000),
    });

    const data: ApiResponse<T> = await response.json().catch(() => ({
      success: response.ok,
      message: response.statusText,
      data: null as any,
    }));

    if (!response.ok) {
      const err = new ApiError(data.message || "An API error occurred", response.status, data.code);
      try {
        const { useAuditStore } = await import("@/store/audit-store");
        useAuditStore.getState().logError({
          severity: response.status >= 500 ? "CRITICAL" : "API_ERROR",
          endpoint,
          statusCode: response.status,
          errorCode: data.code || `HTTP_${response.status}`,
          message: data.message || `API request to ${endpoint} returned status ${response.status}`,
          stackTrace: `Request failed at ${url}\nPayload: ${JSON.stringify(options.body || {})}`,
        });
      } catch {}
      throw err;
    }

    return data;
  } catch (error: any) {
    if (error instanceof ApiError) {
      throw error;
    }
    // Only log network errors if live mode is actively configured and online
    if (getApiMode() === "live") {
      try {
        const { useAuthStore } = await import("@/store");
        if (useAuthStore.getState().backendOnline) {
          const { useAuditStore } = await import("@/store/audit-store");
          useAuditStore.getState().logError({
            severity: "NETWORK_OFFLINE",
            endpoint,
            statusCode: 0,
            errorCode: "NETWORK_ERROR",
            message: error.message || "Failed to reach backend server.",
            stackTrace: error.stack || "Network connection failed or request timed out.",
          });
        }
      } catch {}
    }
    throw new ApiError(error.message || "Failed to connect to backend server.", 0, "NETWORK_ERROR");
  }
}

// API Health Check
export async function checkBackendHealth(): Promise<boolean> {
  try {
    const controller = new AbortController();
    const timeoutId = setTimeout(() => controller.abort(), 2500);
    const res = await fetch(`${API_BASE_URL}/health`, {
      method: "GET",
      signal: controller.signal,
    });
    clearTimeout(timeoutId);
    return res.ok;
  } catch {
    return false;
  }
}

// Exported API Services
export const api = {
  // Auth
  auth: {
    login: (phone: string, password: string) =>
      request<{ token: string; user: any }>("/auth/login", {
        method: "POST",
        body: JSON.stringify({ phone, password }),
      }),
    me: () => request<any>("/auth/me"),
    logout: () => request<any>("/auth/logout", { method: "POST" }),
  },
  organizations: {
    synchronize: (name: string) =>
      request<any>("/organizations/synchronize", { method: "POST", body: JSON.stringify({ name }) }),
    current: () => request<any>("/organizations/current"),
    update: (data: Record<string, unknown>) =>
      request<any>("/organizations/current", { method: "PUT", body: JSON.stringify(data) }),
    updateGuaranteePolicy: (limits: Record<string, string>) =>
      request<{ limits: Record<string, string> }>("/organizations/current/guarantee-policy", {
        method: "PUT",
        body: JSON.stringify({ limits }),
      }),
    updateCollateralPolicy: (maxLtvPercent: string) =>
      request<{ maxLtvPercent: string }>("/organizations/current/collateral-policy", {
        method: "PUT",
        body: JSON.stringify({ max_ltv_percent: maxLtvPercent }),
      }),
    updateFinancingPolicy: (policy: Record<string, unknown>) =>
      request<Record<string, unknown>>("/organizations/current/financing-policy", {
        method: "PUT",
        body: JSON.stringify(policy),
      }),
  },

  // Dashboard
  dashboard: {
    getSummary: (branchId?: string | number | null) =>
      request<any>(`/dashboard/summary${branchId ? `?branch_id=${branchId}` : ""}`),
    getTrends: (days = 14, branchId?: string | number | null) =>
      request<any[]>(`/dashboard/trends?days=${days}${branchId ? `&branch_id=${branchId}` : ""}`),
  },

  // Customers
  customers: {
    list: (params?: { search?: string; branch_id?: string | number | null; status?: string }) => {
      const q = new URLSearchParams();
      if (params?.search) q.append("search", params.search);
      if (params?.branch_id) q.append("branch_id", String(params.branch_id));
      if (params?.status) q.append("status", params.status);
      return request<any[]>(`/customers?${q.toString()}`);
    },
    get: (id: string | number) => request<any>(`/customers/${id}`),
    update: (id: string | number, data: any) =>
      request<any>(`/customers/${id}`, {
        method: "PUT",
        body: JSON.stringify(data),
      }),
  },

  customerRegistrations: {
    list: (params?: { status?: string; branch_id?: string; search?: string }) => {
      const q = new URLSearchParams();
      Object.entries(params || {}).forEach(([key, value]) => {
        if (value !== undefined && value !== "") q.set(key, String(value));
      });
      const suffix = q.toString() ? `?${q.toString()}` : "";
      return request<any[]>(`/customer-registrations${suffix}`);
    },
    get: (id: number | string) => request<any>(`/customer-registrations/${id}`),
    create: (payload: Record<string, unknown>) =>
      request<any>("/customer-registrations", { method: "POST", body: JSON.stringify({ payload }) }),
    update: (id: number | string, payload: Record<string, unknown>) =>
      request<any>(`/customer-registrations/${id}`, { method: "PUT", body: JSON.stringify({ payload }) }),
    submit: (id: number | string) =>
      request<any>(`/customer-registrations/${id}/submit`, { method: "POST", body: JSON.stringify({}) }),
    uploadDocument: (id: number | string, key: string, file: File) => {
      const body = new FormData();
      body.append("key", key);
      body.append("file", file);
      return request<any>(`/customer-registrations/${id}/documents`, { method: "POST", body });
    },
    review: (id: number | string, status: string, reviewNotes?: string) =>
      request<any>(`/customer-registrations/${id}/review`, {
        method: "POST",
        body: JSON.stringify({ status, reviewNotes }),
      }),
    downloadDocument: async (id: number | string, key: string): Promise<Blob> => {
      const token = await getAccessToken();
      const response = await fetch(`${API_BASE_URL}/customer-registrations/${id}/documents/${key}`, {
        headers: token ? { Authorization: `Bearer ${token}` } : {},
      });
      if (!response.ok) throw new ApiError("Document download failed", response.status);
      return response.blob();
    },
    reviewGuarantor: (registrationId: number | string, guarantorId: number | string, status: string, reviewNotes?: string) =>
      request<any>(`/customer-registrations/${registrationId}/guarantors/${guarantorId}/review`, {
        method: "POST",
        body: JSON.stringify({ status, reviewNotes }),
      }),
  },

  gl: {
    accounts: () => request<any[]>("/gl/accounts"),
    createAccount: (data: Record<string, unknown>) =>
      request<any>("/gl/accounts", { method: "POST", body: JSON.stringify(data) }),
    journals: (params?: { status?: string; branch_id?: string; event?: string; from?: string; to?: string; per_page?: number; page?: number }) => {
      const q = new URLSearchParams();
      Object.entries(params || {}).forEach(([key, value]) => {
        if (value !== undefined && value !== "") q.set(key, String(value));
      });
      const suffix = q.toString() ? `?${q.toString()}` : "";
      return request<any[]>(`/gl/journals${suffix}`);
    },
    journal: (id: number | string) => request<any>(`/gl/journals/${id}`),
    createJournal: (data: Record<string, unknown>) =>
      request<any>("/gl/journals", { method: "POST", body: JSON.stringify(data) }),
    submitJournal: (id: number | string) =>
      request<any>(`/gl/journals/${id}/submit`, { method: "POST", body: JSON.stringify({}) }),
    approveJournal: (id: number | string) =>
      request<any>(`/gl/journals/${id}/approve`, { method: "POST", body: JSON.stringify({}) }),
    rejectJournal: (id: number | string, reason: string) =>
      request<any>(`/gl/journals/${id}/reject`, { method: "POST", body: JSON.stringify({ reason }) }),
    reverseJournal: (id: number | string, reason: string) =>
      request<any>(`/gl/journals/${id}/reverse`, { method: "POST", body: JSON.stringify({ reason }) }),
    periods: () => request<any[]>("/gl/periods"),
    closeReadiness: (id: number | string) => request<any>(`/gl/periods/${id}/close-readiness`),
    closePeriod: (id: number | string) =>
      request<any>(`/gl/periods/${id}/close`, { method: "POST", body: JSON.stringify({}) }),
    reopenPeriod: (id: number | string, reason: string) =>
      request<any>(`/gl/periods/${id}/reopen`, { method: "POST", body: JSON.stringify({ reason }) }),
    lockPeriod: (id: number | string) =>
      request<any>(`/gl/periods/${id}/lock`, { method: "POST", body: JSON.stringify({}) }),
    trialBalance: (params?: { as_of?: string; branch_id?: string }) => {
      const q = new URLSearchParams();
      Object.entries(params || {}).forEach(([key, value]) => {
        if (value !== undefined && value !== "") q.set(key, String(value));
      });
      const suffix = q.toString() ? `?${q.toString()}` : "";
      return request<any>(`/reports/trial-balance${suffix}`);
    },
  },

  guarantors: {
    list: (params?: { search?: string; branch_id?: string; status?: string; date_from?: string; date_to?: string; per_page?: number; page?: number }) => {
      const query = new URLSearchParams();
      Object.entries(params || {}).forEach(([key, value]) => {
        if (value !== undefined && value !== "") query.set(key, String(value));
      });
      return request<GuarantorProfile[]>(`/guarantors?${query.toString()}`);
    },
    summary: () => request<GuarantorSummary>("/guarantors/summary"),
    get: (id: string) => request<GuarantorProfile>(`/guarantors/${id}`),
    create: (data: Record<string, unknown>) => request<GuarantorProfile>("/guarantors", { method: "POST", body: JSON.stringify(data) }),
    update: (id: string, data: Record<string, unknown>) => request<GuarantorProfile>(`/guarantors/${id}`, { method: "PUT", body: JSON.stringify(data) }),
    submit: (id: string, data: Record<string, unknown>) => request<GuarantorProfile>(`/guarantors/${id}/submit`, { method: "POST", body: JSON.stringify(data) }),
    review: (id: string, data: Record<string, unknown>) => request<GuarantorProfile>(`/guarantors/${id}/review`, { method: "POST", body: JSON.stringify(data) }),
    uploadDocument: (id: string, documentType: string, file: File) => {
      const body = new FormData();
      body.append("document_type", documentType);
      body.append("file", file);
      return request<GuarantorProfile>(`/guarantors/${id}/documents`, { method: "POST", body });
    },
    createAssessment: (id: string, data: Record<string, unknown>) =>
      request<any>(`/guarantors/${id}/assessments`, { method: "POST", body: JSON.stringify(data) }),
    reviewAssessment: (id: string, assessmentId: string, data: Record<string, unknown>) =>
      request<any>(`/guarantors/${id}/assessments/${assessmentId}/review`, { method: "POST", body: JSON.stringify(data) }),
    deactivate: (id: string) => request<GuarantorProfile>(`/guarantors/${id}/deactivate`, { method: "POST", body: JSON.stringify({}) }),
  },

  guarantees: {
    list: (params?: { search?: string; status?: string; guarantor_id?: string; date_from?: string; date_to?: string; per_page?: number; page?: number }) => {
      const query = new URLSearchParams();
      Object.entries(params || {}).forEach(([key, value]) => {
        if (value !== undefined && value !== "") query.set(key, String(value));
      });
      return request<GuaranteeCommitment[]>(`/guarantees?${query.toString()}`);
    },
    create: (data: Record<string, unknown>, consentEvidence?: File) => {
      if (!consentEvidence) {
        return request<GuaranteeCommitment>("/guarantees", { method: "POST", body: JSON.stringify(data) });
      }
      const body = new FormData();
      Object.entries(data).forEach(([key, value]) => body.append(key, String(value ?? "")));
      body.append("consent_evidence", consentEvidence);
      return request<GuaranteeCommitment>("/guarantees", { method: "POST", body });
    },
    approve: (id: string, data: Record<string, unknown>) => request<GuaranteeCommitment>(`/guarantees/${id}/approve`, { method: "POST", body: JSON.stringify(data) }),
    activate: (id: string) => request<GuaranteeCommitment>(`/guarantees/${id}/activate`, { method: "POST", body: JSON.stringify({}) }),
    release: (id: string, data: Record<string, unknown>, evidence?: File) => {
      if (!evidence) {
        return request<GuaranteeCommitment>(`/guarantees/${id}/release`, { method: "POST", body: JSON.stringify(data) });
      }
      const body = new FormData();
      Object.entries(data).forEach(([key, value]) => body.append(key, String(value ?? "")));
      body.append("evidence", evidence);
      return request<GuaranteeCommitment>(`/guarantees/${id}/release`, { method: "POST", body });
    },
    dispute: (id: string, data: Record<string, unknown>) => request<GuaranteeCommitment>(`/guarantees/${id}/dispute`, { method: "POST", body: JSON.stringify(data) }),
  },

  collaterals: {
    list: (params?: { search?: string; branch_id?: string; status?: string; category?: string; customer_id?: string; date_from?: string; date_to?: string; per_page?: number; page?: number }) => {
      const query = new URLSearchParams();
      Object.entries(params || {}).forEach(([key, value]) => {
        if (value !== undefined && value !== "") query.set(key, String(value));
      });
      return request<CollateralAsset[]>(`/collaterals?${query.toString()}`);
    },
    summary: () => request<CollateralSummary>("/collaterals/summary"),
    get: (id: string) => request<CollateralAsset>(`/collaterals/${id}`),
    create: (data: Record<string, unknown>) => request<CollateralAsset>("/collaterals", { method: "POST", body: JSON.stringify(data) }),
    update: (id: string, data: Record<string, unknown>) => request<CollateralAsset>(`/collaterals/${id}`, { method: "PUT", body: JSON.stringify(data) }),
    submit: (id: string) => request<CollateralAsset>(`/collaterals/${id}/submit`, { method: "POST", body: JSON.stringify({}) }),
    review: (id: string, data: Record<string, unknown>) => request<CollateralAsset>(`/collaterals/${id}/review`, { method: "POST", body: JSON.stringify(data) }),
    createValuation: (id: string, data: Record<string, unknown>) =>
      request<any>(`/collaterals/${id}/valuations`, { method: "POST", body: JSON.stringify(data) }),
    reviewValuation: (id: string, valuationId: string, data: Record<string, unknown>) =>
      request<any>(`/collaterals/${id}/valuations/${valuationId}/review`, { method: "POST", body: JSON.stringify(data) }),
    uploadDocument: (id: string, documentType: string, file: File) => {
      const body = new FormData();
      body.append("document_type", documentType);
      body.append("file", file);
      return request<CollateralAsset>(`/collaterals/${id}/documents`, { method: "POST", body });
    },
    downloadDocument: async (id: string, documentId: string, filename: string): Promise<void> => {
      const token = await getAccessToken();
      const response = await fetch(`${API_BASE_URL}/collaterals/${id}/documents/${documentId}`, {
        headers: token ? { Authorization: `Bearer ${token}` } : {},
      });
      if (!response.ok) {
        throw new ApiError("The document could not be downloaded.", response.status);
      }
      const blob = await response.blob();
      const url = URL.createObjectURL(blob);
      const link = document.createElement("a");
      link.href = url;
      link.download = filename;
      link.click();
      URL.revokeObjectURL(url);
    },
    pledge: (id: string, loanId: string) =>
      request<CollateralAsset>(`/collaterals/${id}/pledges`, { method: "POST", body: JSON.stringify({ loan_id: loanId }) }),
    release: (id: string, pledgeId: string, data: Record<string, unknown>, evidence?: File) => {
      if (!evidence) {
        return request<CollateralAsset>(`/collaterals/${id}/pledges/${pledgeId}/release`, { method: "POST", body: JSON.stringify(data) });
      }
      const body = new FormData();
      Object.entries(data).forEach(([key, value]) => body.append(key, String(value ?? "")));
      body.append("evidence", evidence);
      return request<CollateralAsset>(`/collaterals/${id}/pledges/${pledgeId}/release`, { method: "POST", body });
    },
  },

  financingApplications: {
    list: (params?: {
      search?: string; branch_id?: string; status?: string; product?: string;
      customer_type?: string; officer_id?: string; date_from?: string; date_to?: string;
      amount_min?: string; amount_max?: string; per_page?: number; page?: number;
    }) => {
      const query = new URLSearchParams();
      Object.entries(params || {}).forEach(([key, value]) => {
        if (value !== undefined && value !== "") query.set(key, String(value));
      });
      return request<FinancingApplication[]>(`/financing-applications?${query.toString()}`);
    },
    summary: () => request<FinancingApplicationSummary>("/financing-applications/summary"),
    get: (id: string) => request<FinancingApplication>(`/financing-applications/${id}`),
    create: (data: Record<string, unknown>) =>
      request<FinancingApplication>("/financing-applications", { method: "POST", body: JSON.stringify(data) }),
    update: (id: string, data: Record<string, unknown>) =>
      request<FinancingApplication>(`/financing-applications/${id}`, { method: "PUT", body: JSON.stringify(data) }),
    submit: (id: string) =>
      request<FinancingApplication>(`/financing-applications/${id}/submit`, { method: "POST", body: JSON.stringify({}) }),
    decide: (id: string, data: { action: string; notes?: string }) =>
      request<FinancingApplication>(`/financing-applications/${id}/decision`, { method: "POST", body: JSON.stringify(data) }),
    uploadDocument: (id: string, documentType: string, file: File) => {
      const body = new FormData();
      body.append("document_type", documentType);
      body.append("file", file);
      return request<FinancingApplication>(`/financing-applications/${id}/documents`, { method: "POST", body });
    },
    downloadDocument: async (id: string, documentId: string, filename: string): Promise<void> => {
      const token = await getAccessToken();
      const response = await fetch(`${API_BASE_URL}/financing-applications/${id}/documents/${documentId}`, {
        headers: token ? { Authorization: `Bearer ${token}` } : {},
      });
      if (!response.ok) {
        throw new ApiError("The document could not be downloaded.", response.status);
      }
      const blob = await response.blob();
      const url = URL.createObjectURL(blob);
      const link = document.createElement("a");
      link.href = url;
      link.download = filename;
      link.click();
      URL.revokeObjectURL(url);
    },
    attachGuarantor: (id: string, guarantorId: string) =>
      request<any>(`/financing-applications/${id}/guarantors`, { method: "POST", body: JSON.stringify({ guarantor_id: guarantorId }) }),
    detachGuarantor: (id: string, linkId: string) =>
      request<any>(`/financing-applications/${id}/guarantors/${linkId}`, { method: "DELETE" }),
    reviewGuarantorLink: (id: string, linkId: string, data: { status: string; review_notes?: string }) =>
      request<FinancingApplication>(`/financing-applications/${id}/guarantors/${linkId}/review`, { method: "PUT", body: JSON.stringify(data) }),
    attachCollateral: (id: string, collateralAssetId: string) =>
      request<any>(`/financing-applications/${id}/collaterals`, { method: "POST", body: JSON.stringify({ collateral_asset_id: collateralAssetId }) }),
    detachCollateral: (id: string, linkId: string) =>
      request<any>(`/financing-applications/${id}/collaterals/${linkId}`, { method: "DELETE" }),
    reviewCollateralLink: (id: string, linkId: string, data: { status: string; review_notes?: string }) =>
      request<FinancingApplication>(`/financing-applications/${id}/collaterals/${linkId}/review`, { method: "PUT", body: JSON.stringify(data) }),
  },

  // Loans
  loans: {
    list: (params?: { search?: string; branch_id?: string | number | null; status?: string; customer_id?: string | number }) => {
      const q = new URLSearchParams();
      if (params?.search) q.append("search", params.search);
      if (params?.branch_id) q.append("branch_id", String(params.branch_id));
      if (params?.status) q.append("status", params.status);
      if (params?.customer_id) q.append("customer_id", String(params.customer_id));
      return request<any[]>(`/loans?${q.toString()}`);
    },
    get: (id: string | number) => request<any>(`/loans/${id}`),
    getSchedule: (id: string | number) => request<any>(`/loans/${id}/schedule`),
    create: (data: {
      customer_id: number | string;
      principal_amount: number;
      service_charge_pct?: number;
      duration_weeks?: number;
      start_date?: string;
      purpose?: string;
    }) =>
      request<any>("/loans", {
        method: "POST",
        body: JSON.stringify(data),
      }),
  },

  // Due Queue
  due: {
    list: (params?: { date?: string; branch_id?: string | number | null; search?: string; page?: number; per_page?: number }) => {
      const q = new URLSearchParams();
      if (params?.date) q.append("date", params.date);
      if (params?.branch_id) q.append("branch_id", String(params.branch_id));
      if (params?.search) q.append("search", params.search);
      if (params?.page) q.append("page", String(params.page));
      if (params?.per_page) q.append("per_page", String(params.per_page));
      return request<any[]>(`/installments/due?${q.toString()}`);
    },
  },

  // Operations: Disbursements
  disbursements: {
    list: (params?: { search?: string; branch_id?: string | number | null; status?: string; per_page?: number }) => {
      const q = new URLSearchParams();
      Object.entries(params || {}).forEach(([key, value]) => {
        if (value !== undefined && value !== "") q.set(key, String(value));
      });
      return request<any[]>(`/disbursements?${q.toString()}`);
    },
    summary: (branchId?: string | number | null) =>
      request<any>(`/disbursements/summary${branchId ? `?branch_id=${branchId}` : ""}`),
    create: (data: Record<string, unknown>) =>
      request<any>("/disbursements", { method: "POST", body: JSON.stringify(data) }),
    get: (id: string | number) => request<any>(`/disbursements/${id}`),
    authorize: (id: string | number) =>
      request<any>(`/disbursements/${id}/authorize`, { method: "POST", body: JSON.stringify({}) }),
    execute: (id: string | number) =>
      request<any>(`/disbursements/${id}/execute`, { method: "POST", body: JSON.stringify({}) }),
    fail: (id: string | number, reason: string) =>
      request<any>(`/disbursements/${id}/fail`, { method: "POST", body: JSON.stringify({ reason }) }),
    cancel: (id: string | number, reason: string) =>
      request<any>(`/disbursements/${id}/cancel`, { method: "POST", body: JSON.stringify({ reason }) }),
  },

  // Operations: Financing Contracts
  contracts: {
    list: (params?: { search?: string; branch_id?: string | number | null; status?: string; product?: string; per_page?: number }) => {
      const q = new URLSearchParams();
      Object.entries(params || {}).forEach(([key, value]) => {
        if (value !== undefined && value !== "") q.set(key, String(value));
      });
      return request<any[]>(`/contracts?${q.toString()}`);
    },
    get: (id: string | number) => request<any>(`/contracts/${id}`),
  },

  // Operations: Repayment Schedules
  schedules: {
    list: (params?: { search?: string; branch_id?: string | number | null; status?: string; product?: string; due_from?: string; due_to?: string; per_page?: number }) => {
      const q = new URLSearchParams();
      Object.entries(params || {}).forEach(([key, value]) => {
        if (value !== undefined && value !== "") q.set(key, String(value));
      });
      return request<any[]>(`/schedules?${q.toString()}`);
    },
    summary: (branchId?: string | number | null) =>
      request<any>(`/schedules/summary${branchId ? `?branch_id=${branchId}` : ""}`),
  },

  // Operations: Arrears & Recovery
  arrears: {
    list: (params?: { search?: string; branch_id?: string | number | null; bucket?: string; per_page?: number }) => {
      const q = new URLSearchParams();
      Object.entries(params || {}).forEach(([key, value]) => {
        if (value !== undefined && value !== "") q.set(key, String(value));
      });
      return request<any[]>(`/arrears?${q.toString()}`);
    },
    summary: (branchId?: string | number | null) =>
      request<any>(`/arrears/summary${branchId ? `?branch_id=${branchId}` : ""}`),
    activities: (loanId: string | number) => request<any[]>(`/loans/${loanId}/recovery-activities`),
    addActivity: (loanId: string | number, data: Record<string, unknown>) =>
      request<any>(`/loans/${loanId}/recovery-activities`, { method: "POST", body: JSON.stringify(data) }),
  },

  // Collections (Atomic)
  collections: {
    list: (params?: { date?: string; branch_id?: string | number | null; staff_id?: string | number; search?: string }) => {
      const q = new URLSearchParams();
      if (params?.date) q.append("date", params.date);
      if (params?.branch_id) q.append("branch_id", String(params.branch_id));
      if (params?.staff_id) q.append("staff_id", String(params.staff_id));
      if (params?.search) q.append("search", params.search);
      return request<any[]>(`/collections?${q.toString()}`);
    },
    create: (data: {
      customer_id: number | string;
      loan_id?: number | string | null;
      installment_id?: number | string | null;
      loan_amount?: number | string;
      savings_amount?: number | string;
      payment_method?: string;
      payment_reference?: string;
      collection_date?: string;
      idempotency_key?: string;
    }) =>
      request<any>("/collections", {
        method: "POST",
        body: JSON.stringify(data),
      }),
    get: (id: string | number) => request<any>(`/collections/${id}`),
    getReceipt: (id: string | number) => request<any>(`/collections/${id}/receipt`),
  },

  // Savings
  savings: {
    list: (params?: { search?: string; branch_id?: string | number | null }) => {
      const q = new URLSearchParams();
      if (params?.search) q.append("search", params.search);
      if (params?.branch_id) q.append("branch_id", String(params.branch_id));
      return request<any[]>(`/savings?${q.toString()}`);
    },
    get: (id: string | number) => request<any>(`/savings/${id}`),
    deposit: (id: string | number, amount: number, note?: string) =>
      request<any>(`/savings/${id}/deposit`, {
        method: "POST",
        body: JSON.stringify({ amount, note }),
      }),
    withdraw: (id: string | number, amount: number, note?: string) =>
      request<any>(`/savings/${id}/withdraw`, {
        method: "POST",
        body: JSON.stringify({ amount, note }),
      }),
  },

  // Branches
  branches: {
    list: () => request<any[]>("/branches"),
    create: (data: any) =>
      request<any>("/branches", {
        method: "POST",
        body: JSON.stringify(data),
      }),
    get: (id: string | number) => request<any>(`/branches/${id}`),
    update: (id: string | number, data: any) =>
      request<any>(`/branches/${id}`, {
        method: "PUT",
        body: JSON.stringify(data),
      }),
  },

  // Staff
  staff: {
    list: (params?: { search?: string; branch_id?: string | number | null; role?: string }) => {
      const q = new URLSearchParams();
      if (params?.search) q.append("search", params.search);
      if (params?.branch_id) q.append("branch_id", String(params.branch_id));
      if (params?.role) q.append("role", params.role);
      return request<any[]>(`/staff?${q.toString()}`);
    },
    create: (data: any) =>
      request<any>("/staff", {
        method: "POST",
        body: JSON.stringify(data),
      }),
    get: (id: string | number) => request<any>(`/staff/${id}`),
    update: (id: string | number, data: any) =>
      request<any>(`/staff/${id}`, {
        method: "PUT",
        body: JSON.stringify(data),
      }),
  },

  // Reports
  reports: {
    dailyCollection: (date?: string, branchId?: string | number | null) => {
      const q = new URLSearchParams();
      if (date) q.append("date", date);
      if (branchId) q.append("branch_id", String(branchId));
      return request<any>(`/reports/daily-collection?${q.toString()}`);
    },
    loanPortfolio: (branchId?: string | number | null, status?: string) => {
      const q = new URLSearchParams();
      if (branchId) q.append("branch_id", String(branchId));
      if (status) q.append("status", status);
      return request<any>(`/reports/loan-portfolio?${q.toString()}`);
    },
    savingsLedger: (branchId?: string | number | null) => {
      const q = new URLSearchParams();
      if (branchId) q.append("branch_id", String(branchId));
      return request<any>(`/reports/savings?${q.toString()}`);
    },
    branchAudit: () => request<any[]>("/reports/branch-audit"),
  },

  // Settings
  settings: {
    get: () => request<any>("/settings"),
    update: (data: any) =>
      request<any>("/settings", {
        method: "PUT",
        body: JSON.stringify(data),
      }),
  },
};
