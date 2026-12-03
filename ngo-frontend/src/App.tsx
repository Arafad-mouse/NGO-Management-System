import React, { useEffect } from "react";
import { BrowserRouter, Routes, Route, Navigate } from "react-router-dom";
import { syncAllDataFromBackend, useAuthStore } from "@/store";
import { AppLayout } from "@/components/layout/AppLayout";
import { LegacyLoginPage, LoginPage, SignUpPage } from "@/pages/auth/LoginPage";
import { ClerkSessionBridge } from "@/pages/auth/ClerkSessionBridge";
import { OrganizationCreatePage, OrganizationSetupPage } from "@/pages/auth/OrganizationOnboardingPage";

// Admin Pages
import { DashboardPage } from "@/pages/admin/DashboardPage";
import { CustomersPage } from "@/pages/admin/CustomersPage";
import { CustomerDetailPage } from "@/pages/admin/CustomerDetailPage";
import { GuarantorsPage } from "@/pages/admin/GuarantorsPage";
import { GuarantorProfilePage } from "@/pages/admin/GuarantorProfilePage";
import { CollateralPage } from "@/pages/admin/CollateralPage";
import { CollateralProfilePage } from "@/pages/admin/CollateralProfilePage";
import { FinancingApplicationsPage } from "@/pages/admin/FinancingApplicationsPage";
import { FinancingApplicationWizardPage } from "@/pages/admin/FinancingApplicationWizardPage";
import { FinancingApplicationDetailPage } from "@/pages/admin/FinancingApplicationDetailPage";
import { ApprovalsPage } from "@/pages/admin/ApprovalsPage";
import { KycReviewQueuePage } from "@/pages/admin/KycReviewQueuePage";
import { KycReviewDetailPage } from "@/pages/admin/KycReviewDetailPage";
import { ChartOfAccountsPage } from "@/pages/admin/ChartOfAccountsPage";
import { JournalEntriesPage } from "@/pages/admin/JournalEntriesPage";
import { FiscalPeriodsPage } from "@/pages/admin/FiscalPeriodsPage";
import { TrialBalancePage } from "@/pages/admin/TrialBalancePage";
import { LoansPage } from "@/pages/admin/LoansPage";
import { SavingsPage } from "@/pages/admin/SavingsPage";
import { DuePage } from "@/pages/admin/DuePage";
import { DisbursementsPage } from "@/pages/admin/DisbursementsPage";
import { SchedulesPage } from "@/pages/admin/SchedulesPage";
import { ArrearsPage } from "@/pages/admin/ArrearsPage";
import { BranchesPage } from "@/pages/admin/BranchesPage";
import { StaffPage } from "@/pages/admin/StaffPage";
import { ReportsPage } from "@/pages/admin/ReportsPage";
import { SettingsPage } from "@/pages/admin/SettingsPage";
import { ModulePlaceholderPage } from "@/pages/admin/ModulePlaceholderPage";

// Staff Pages
import { StaffDashboardPage } from "@/pages/staff/StaffDashboardPage";
import { StaffDuePage } from "@/pages/staff/StaffDuePage";
import { StaffCustomersPage } from "@/pages/staff/StaffCustomersPage";
import { StaffCollectionsPage } from "@/pages/staff/StaffCollectionsPage";

// Customer Pages
import { CustomerOverviewPage } from "@/pages/customer/CustomerOverviewPage";
import { CustomerLoanPage } from "@/pages/customer/CustomerLoanPage";
import { CustomerSavingsPage } from "@/pages/customer/CustomerSavingsPage";
import { CustomerReceiptsPage } from "@/pages/customer/CustomerReceiptsPage";

// Shared Pages
import { UserProfilePage } from "@/pages/shared/UserProfilePage";

// Protected Route Guard Wrapper
const ProtectedLayout: React.FC<{ allowedRoles?: string[] }> = ({ allowedRoles }) => {
  const { isAuthenticated, isInitializing, user } = useAuthStore();

  // Legacy sessions survive reloads via persisted auth but entity stores reset to
  // demo seeds — re-sync once per authenticated mount so live pages see real data.
  useEffect(() => {
    if (isAuthenticated && user) void syncAllDataFromBackend();
  }, [isAuthenticated, user?.id]);

  if (import.meta.env.VITE_CLERK_PUBLISHABLE_KEY && isInitializing) {
    return <div role="status" className="p-8 text-center text-sm text-slate-600">Checking your secure session…</div>;
  }

  if (!isAuthenticated || !user) {
    return <Navigate to="/login" replace />;
  }

  if (allowedRoles && !allowedRoles.includes(user.role)) {
    if (["admin", "manager"].includes(user.role)) return <Navigate to="/admin/dashboard" replace />;
    if (user.role === "staff") return <Navigate to="/staff/dashboard" replace />;
    return <Navigate to="/customer/overview" replace />;
  }

  return <AppLayout />;
};

// Root redirection helper
const RootRedirect: React.FC = () => {
  const { isAuthenticated, isInitializing, user } = useAuthStore();

  if (import.meta.env.VITE_CLERK_PUBLISHABLE_KEY && isInitializing) {
    return <div role="status" className="p-8 text-center text-sm text-slate-600">Checking your secure session…</div>;
  }

  if (!isAuthenticated || !user) {
    return <Navigate to="/login" replace />;
  }

  if (["admin", "manager"].includes(user.role)) return <Navigate to="/admin/dashboard" replace />;
  if (user.role === "staff") return <Navigate to="/staff/dashboard" replace />;
  return <Navigate to="/customer/overview" replace />;
};

export function App() {
  const clerkEnabled = Boolean(import.meta.env.VITE_CLERK_PUBLISHABLE_KEY);

  return (
    <BrowserRouter>
      {clerkEnabled && <ClerkSessionBridge />}
      <Routes>
        {/* Public Authentication Route */}
        <Route path="/login" element={<LoginPage />} />
        <Route path="/legacy-login" element={<LegacyLoginPage />} />
        {clerkEnabled && <Route path="/sign-up" element={<SignUpPage />} />}
        {clerkEnabled && <Route path="/onboarding/organization" element={<OrganizationCreatePage />} />}
        {clerkEnabled && <Route path="/onboarding/setup" element={<OrganizationSetupPage />} />}

        {/* Root Redirect */}
        <Route path="/" element={<RootRedirect />} />

        {/* ─── ADMIN PORTAL ROUTES ─────────────────────────────────── */}
        <Route element={<ProtectedLayout allowedRoles={["admin", "manager"]} />}>
          <Route path="/admin/dashboard" element={<DashboardPage />} />
          <Route path="/admin/customers" element={<CustomersPage />} />
          <Route path="/admin/kyc-review" element={<KycReviewQueuePage />} />
          <Route path="/admin/kyc-review/:id" element={<KycReviewDetailPage />} />
          <Route path="/admin/customers/:id" element={<CustomerDetailPage />} />
          <Route path="/admin/guarantors" element={<GuarantorsPage />} />
          <Route path="/admin/guarantors/:id" element={<GuarantorProfilePage />} />
          <Route path="/admin/collateral" element={<CollateralPage />} />
          <Route path="/admin/collateral/:id" element={<CollateralProfilePage />} />
          <Route path="/admin/financing-applications" element={<FinancingApplicationsPage />} />
          <Route path="/admin/financing-applications/new" element={<FinancingApplicationWizardPage />} />
          <Route path="/admin/financing-applications/:id" element={<FinancingApplicationDetailPage />} />
          <Route path="/admin/financing-applications/:id/edit" element={<FinancingApplicationWizardPage />} />
          <Route path="/admin/approvals" element={<ApprovalsPage />} />
          <Route path="/admin/accounting/accounts" element={<ChartOfAccountsPage />} />
          <Route path="/admin/accounting/journals" element={<JournalEntriesPage />} />
          <Route path="/admin/accounting/periods" element={<FiscalPeriodsPage />} />
          <Route path="/admin/accounting/trial-balance" element={<TrialBalancePage />} />
          <Route path="/admin/loans" element={<LoansPage />} />
          <Route path="/admin/savings" element={<SavingsPage />} />
          <Route path="/admin/due" element={<DuePage />} />
          <Route path="/admin/disbursements" element={<DisbursementsPage />} />
          <Route path="/admin/schedules" element={<SchedulesPage />} />
          <Route path="/admin/arrears" element={<ArrearsPage />} />
          <Route path="/admin/branches" element={<BranchesPage />} />
          <Route path="/admin/staff" element={<StaffPage />} />
          <Route path="/admin/reports" element={<ReportsPage />} />
          <Route path="/admin/settings" element={<SettingsPage />} />
          <Route path="/admin/profile" element={<UserProfilePage />} />
          {/* Placeholder for roadmap modules (groups, murabaha, treasury, etc.) */}
          <Route path="/admin/:module" element={<ModulePlaceholderPage />} />
        </Route>

        {/* ─── STAFF FIELD PORTAL ROUTES ───────────────────────────── */}
        <Route element={<ProtectedLayout allowedRoles={["staff"]} />}>
          <Route path="/staff/dashboard" element={<StaffDashboardPage />} />
          <Route path="/staff/due" element={<StaffDuePage />} />
          <Route path="/staff/customers" element={<StaffCustomersPage />} />
          <Route path="/staff/guarantors" element={<GuarantorsPage />} />
          <Route path="/staff/guarantors/:id" element={<GuarantorProfilePage />} />
          <Route path="/staff/collateral" element={<CollateralPage />} />
          <Route path="/staff/collateral/:id" element={<CollateralProfilePage />} />
          <Route path="/staff/financing-applications" element={<FinancingApplicationsPage />} />
          <Route path="/staff/financing-applications/new" element={<FinancingApplicationWizardPage />} />
          <Route path="/staff/financing-applications/:id" element={<FinancingApplicationDetailPage />} />
          <Route path="/staff/financing-applications/:id/edit" element={<FinancingApplicationWizardPage />} />
          <Route path="/staff/collections" element={<StaffCollectionsPage />} />
          <Route path="/staff/profile" element={<UserProfilePage />} />
        </Route>

        {/* ─── CUSTOMER SELF-SERVICE PORTAL ROUTES ─────────────────── */}
        <Route element={<ProtectedLayout allowedRoles={["customer"]} />}>
          <Route path="/customer/overview" element={<CustomerOverviewPage />} />
          <Route path="/customer/loan" element={<CustomerLoanPage />} />
          <Route path="/customer/savings" element={<CustomerSavingsPage />} />
          <Route path="/customer/receipts" element={<CustomerReceiptsPage />} />
          <Route path="/customer/profile" element={<UserProfilePage />} />
        </Route>

        {/* Catch-all fallback */}
        <Route path="*" element={<RootRedirect />} />
      </Routes>
    </BrowserRouter>
  );
}

export default App;
