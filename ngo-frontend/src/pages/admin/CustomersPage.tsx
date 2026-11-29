import React, { useState, useEffect } from "react";
import {
  useCustomerStore,
  useLoanStore,
  useSavingsStore,
  useBranchStore,
  useStaffStore,
} from "@/store";
import { formatCurrency, getInitials } from "@/lib/utils";
import type { Customer } from "@/types";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Badge } from "@/components/ui/badge";
import { Avatar, AvatarFallback, AvatarImage } from "@/components/ui/avatar";
import { CustomerRegistrationWizard } from "@/components/customer/CustomerRegistrationWizard";
import {
  Search,
  Filter,
  CreditCard,
  PiggyBank,
  Phone,
  MapPin,
  Eye,
  HandCoins,
  UserCheck,
} from "@/lib/icons";
import { useNavigate } from "react-router-dom";
import { CombinedCollectionModal } from "@/components/collection/CombinedCollectionModal";
import { TableSkeleton } from "@/components/ui/loading-state";
import { StatCard } from "@/components/ui/stat-card";
import { EmptyState } from "@/components/ui/empty-state";
import { ErrorBoundary } from "@/components/ui/error-state";

type CustomerFilters = {
  branchId: string;
  status: string;
  occupation: string;
  staffId: string;
  financing: string;
  savings: string;
  registeredFrom: string;
  registeredTo: string;
  area: string;
  minSavings: string;
  maxSavings: string;
  minFinancing: string;
  maxFinancing: string;
};

const createDefaultFilters = (): CustomerFilters => ({
  branchId: "all",
  status: "all",
  occupation: "all",
  staffId: "all",
  financing: "all",
  savings: "all",
  registeredFrom: "",
  registeredTo: "",
  area: "",
  minSavings: "",
  maxSavings: "",
  minFinancing: "",
  maxFinancing: "",
});

export const CustomersPage: React.FC = () => {
  const { customers } = useCustomerStore();
  const { loans } = useLoanStore();
  const { accounts } = useSavingsStore();
  const { branches } = useBranchStore();
  const { staff } = useStaffStore();
  const navigate = useNavigate();

  const [search, setSearch] = useState("");
  const [filters, setFilters] = useState<CustomerFilters>(createDefaultFilters);
  const [appliedFilters, setAppliedFilters] = useState<CustomerFilters>(createDefaultFilters);
  const [isAddModalOpen, setIsAddModalOpen] = useState(false);
  const [selectedCustomerIdForCollect, setSelectedCustomerIdForCollect] = useState<string | null>(null);
  const [isLoading, setIsLoading] = useState(true);

  useEffect(() => {
    const t = setTimeout(() => setIsLoading(false), 550);
    return () => clearTimeout(t);
  }, []);

  const updateFilter = (key: keyof CustomerFilters, value: string) => {
    setFilters((current) => ({ ...current, [key]: value }));
  };

  const resetFilters = () => {
    setSearch("");
    setFilters(createDefaultFilters());
    setAppliedFilters(createDefaultFilters());
  };

  const occupations = Array.from(
    new Set(customers.flatMap((customer) => customer.occupation ? [customer.occupation] : []))
  ).sort((a, b) => a.localeCompare(b));

  const filteredCustomers = customers.filter((customer) => {
    const query = search.trim().toLowerCase();
    const matchesSearch =
      !query ||
      [customer.name, customer.customerId, customer.phone, customer.address, customer.nid ?? ""]
        .some((value) => value.toLowerCase().includes(query));
    const customerLoans = loans.filter((loan) => loan.customerId === customer.id);
    const openLoans = customerLoans.filter((loan) => loan.status === "active" || loan.status === "overdue");
    const financingDue = openLoans.reduce((sum, loan) => sum + loan.outstanding, 0);
    const savingsAccount = accounts.find((account) => account.customerId === customer.id);
    const savingsBalance = savingsAccount?.balance ?? 0;
    const registeredAt = customer.registeredAt.slice(0, 10);
    const inRange = (value: number, min: string, max: string) => {
      const minimum = min === "" ? undefined : Number(min);
      const maximum = max === "" ? undefined : Number(max);
      return (
        (minimum === undefined || !Number.isFinite(minimum) || value >= minimum) &&
        (maximum === undefined || !Number.isFinite(maximum) || value <= maximum)
      );
    };

    return (
      matchesSearch &&
      (appliedFilters.branchId === "all" || customer.branchId === appliedFilters.branchId) &&
      (appliedFilters.status === "all" || String(customer.status) === appliedFilters.status) &&
      (appliedFilters.occupation === "all" || customer.occupation === appliedFilters.occupation) &&
      (appliedFilters.staffId === "all" || customer.staffId === appliedFilters.staffId) &&
      (appliedFilters.financing === "all" ||
        (appliedFilters.financing === "open" && openLoans.length > 0) ||
        (appliedFilters.financing === "overdue" && customerLoans.some((loan) => loan.status === "overdue")) ||
        (appliedFilters.financing === "none" && openLoans.length === 0)) &&
      (appliedFilters.savings === "all" ||
        (appliedFilters.savings === "has-account" && Boolean(savingsAccount)) ||
        (appliedFilters.savings === "no-account" && !savingsAccount)) &&
      (!appliedFilters.registeredFrom || registeredAt >= appliedFilters.registeredFrom) &&
      (!appliedFilters.registeredTo || registeredAt <= appliedFilters.registeredTo) &&
      (!appliedFilters.area || customer.address.toLowerCase().includes(appliedFilters.area.toLowerCase())) &&
      inRange(savingsBalance, appliedFilters.minSavings, appliedFilters.maxSavings) &&
      inRange(financingDue, appliedFilters.minFinancing, appliedFilters.maxFinancing)
    );
  });
  const hasFilters =
    Boolean(search.trim()) ||
    Object.values(appliedFilters).some((value) => value !== "" && value !== "all");

  const totalMembers = customers.length;

  if (isLoading) {
    return (
      <div className="space-y-6 pb-16">
        <div className="flex items-center justify-between">
          <div className="h-8 w-64 animate-pulse rounded-xl bg-slate-200 dark:bg-slate-800" />
          <div className="h-10 w-36 animate-pulse rounded-xl bg-slate-200 dark:bg-slate-800" />
        </div>
        <div className="h-16 w-full animate-pulse rounded-2xl bg-slate-100 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-800" />
        <TableSkeleton rows={7} cols={7} />
      </div>
    );
  }

  return (
    <ErrorBoundary fallbackTitle="Member Directory Render Error">
    <div className="space-y-6 animate-fade-in pb-16">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <h1 className="text-2xl sm:text-3xl font-extrabold tracking-tight text-slate-900 dark:text-white">
            Customer Directory
          </h1>
          <p className="text-xs sm:text-sm text-slate-500 dark:text-slate-400 mt-1">
            Registered microfinance borrowers, savings account holders, and KYC profiles.
          </p>
        </div>

        <Button
          onClick={() => setIsAddModalOpen(true)}
          className="gap-2 bg-brand-700 hover:bg-brand-800 text-white font-semibold shadow-xs"
        >
          Register New Customer
        </Button>
      </div>

      {/* Summary KPI Cards */}
      <div className="flex flex-wrap gap-4">
        <StatCard
          title="Total Registered"
          value={totalMembers}
          subtitle="Active Members"
        />
        <StatCard
          title="Active Borrowers"
          value={customers.filter((c) => loans.some((l) => l.customerId === c.id && l.status === "active")).length}
          subtitle="Running Active Loans"
        />
        <StatCard
          title="Savings Savers"
          value={accounts.length}
          subtitle="Weekly Depositors"
        />
        <StatCard
          title="KYC Verified"
          value="100%"
          subtitle="NID & Biometrics Checked"
        />
      </div>

      <div className="grid grid-cols-1 items-start gap-5 lg:grid-cols-[278px_minmax(0,1fr)]">
        <Card className="rounded-2xl border-0 bg-[#F7F8F6] p-4 shadow-none dark:bg-slate-800/60">
          <div className="flex items-center justify-between border-b border-slate-200 pb-4 dark:border-slate-700">
            <h2 className="flex items-center gap-2 text-base font-bold text-slate-900 dark:text-white">
              <Filter className="h-4 w-4 text-slate-500" />
              Filters
            </h2>
            <button
              type="button"
              onClick={resetFilters}
              className="text-xs font-semibold text-slate-500 hover:text-slate-900 dark:hover:text-white"
            >
              Reset
            </button>
          </div>

          <form
            className="space-y-4 pt-4"
            onSubmit={(event) => {
              event.preventDefault();
              setAppliedFilters({ ...filters });
            }}
          >
            <div className="space-y-3">
              <label htmlFor="customer-branch-filter" className="text-xs font-semibold text-slate-700 dark:text-slate-200">
                Branch
              </label>
              <select
                id="customer-branch-filter"
                value={filters.branchId}
                onChange={(event) => updateFilter("branchId", event.target.value)}
                className="flex h-9 w-full rounded-lg border-0 bg-white px-3 text-xs font-medium text-slate-700 outline-none ring-1 ring-slate-200 focus:ring-2 focus:ring-brand-600 dark:bg-slate-900 dark:text-slate-200 dark:ring-slate-700"
              >
                <option value="all">All Branches</option>
                {branches.map((branch) => (
                  <option key={branch.id} value={branch.id}>{branch.name}</option>
                ))}
              </select>
            </div>

            <div className="space-y-3">
              <label htmlFor="customer-occupation-filter" className="text-xs font-semibold text-slate-700 dark:text-slate-200">
                Occupation
              </label>
              <select
                id="customer-occupation-filter"
                value={filters.occupation}
                onChange={(event) => updateFilter("occupation", event.target.value)}
                className="flex h-9 w-full rounded-lg border-0 bg-white px-3 text-xs font-medium text-slate-700 outline-none ring-1 ring-slate-200 focus:ring-2 focus:ring-brand-600 dark:bg-slate-900 dark:text-slate-200 dark:ring-slate-700"
              >
                <option value="all">All Occupations</option>
                {occupations.map((occupation) => (
                  <option key={occupation} value={occupation}>{occupation}</option>
                ))}
              </select>
            </div>

            <div className="space-y-3">
              <label htmlFor="customer-staff-filter" className="text-xs font-semibold text-slate-700 dark:text-slate-200">
                Assigned Staff
              </label>
              <select
                id="customer-staff-filter"
                value={filters.staffId}
                onChange={(event) => updateFilter("staffId", event.target.value)}
                className="flex h-9 w-full rounded-lg border-0 bg-white px-3 text-xs font-medium text-slate-700 outline-none ring-1 ring-slate-200 focus:ring-2 focus:ring-brand-600 dark:bg-slate-900 dark:text-slate-200 dark:ring-slate-700"
              >
                <option value="all">All Staff</option>
                {staff.map((member) => (
                  <option key={member.id} value={member.id}>{member.name}</option>
                ))}
              </select>
            </div>

            <div className="space-y-3">
              <label htmlFor="customer-status-filter" className="text-xs font-semibold text-slate-700 dark:text-slate-200">
                Member Status
              </label>
              <select
                id="customer-status-filter"
                value={filters.status}
                onChange={(event) => updateFilter("status", event.target.value)}
                className="flex h-9 w-full rounded-lg border-0 bg-white px-3 text-xs font-medium text-slate-700 outline-none ring-1 ring-slate-200 focus:ring-2 focus:ring-brand-600 dark:bg-slate-900 dark:text-slate-200 dark:ring-slate-700"
              >
                <option value="all">All Statuses</option>
                <option value="active">Active</option>
                <option value="overdue">Overdue</option>
                <option value="inactive">Inactive</option>
                <option value="blacklisted">Blacklisted</option>
              </select>
            </div>

            <div className="grid grid-cols-1 gap-4 border-t border-slate-200 pt-4 dark:border-slate-700">
              <div className="space-y-3">
                <label htmlFor="customer-financing-filter" className="text-xs font-semibold text-slate-700 dark:text-slate-200">
                  Financing
                </label>
                <select
                  id="customer-financing-filter"
                  value={filters.financing}
                  onChange={(event) => updateFilter("financing", event.target.value)}
                  className="flex h-10 w-full rounded-lg border-0 bg-white px-3 text-xs font-medium text-slate-700 outline-none ring-1 ring-slate-200 focus:ring-2 focus:ring-brand-600 dark:bg-slate-900 dark:text-slate-200 dark:ring-slate-700"
                >
                  <option value="all">Any Financing</option>
                  <option value="open">Open Financing</option>
                  <option value="overdue">Overdue Financing</option>
                  <option value="none">No Open Financing</option>
                </select>
              </div>
              <div className="space-y-3">
                <label htmlFor="customer-savings-filter" className="text-xs font-semibold text-slate-700 dark:text-slate-200">
                  Savings Account
                </label>
                <select
                  id="customer-savings-filter"
                  value={filters.savings}
                  onChange={(event) => updateFilter("savings", event.target.value)}
                  className="flex h-10 w-full rounded-lg border-0 bg-white px-3 text-xs font-medium text-slate-700 outline-none ring-1 ring-slate-200 focus:ring-2 focus:ring-brand-600 dark:bg-slate-900 dark:text-slate-200 dark:ring-slate-700"
                >
                  <option value="all">Any Savings Status</option>
                  <option value="has-account">Has Account</option>
                  <option value="no-account">No Account</option>
                </select>
              </div>
            </div>

            <div className="space-y-3 border-t border-slate-200 pt-4 dark:border-slate-700">
              <h3 className="text-xs font-semibold text-slate-700 dark:text-slate-200">Registration Date</h3>
              <div className="grid grid-cols-2 gap-3">
                <Input
                  aria-label="Registered from"
                  className="h-9 text-xs"
                  type="date"
                  value={filters.registeredFrom}
                  onChange={(event) => updateFilter("registeredFrom", event.target.value)}
                />
                <Input
                  aria-label="Registered to"
                  className="h-9 text-xs"
                  type="date"
                  value={filters.registeredTo}
                  onChange={(event) => updateFilter("registeredTo", event.target.value)}
                />
              </div>
            </div>

            <div className="space-y-3">
              <label htmlFor="customer-area-filter" className="text-xs font-semibold text-slate-700 dark:text-slate-200">
                Area / Address
              </label>
              <Input
                id="customer-area-filter"
                className="h-9 text-xs"
                placeholder="Search member area"
                value={filters.area}
                onChange={(event) => updateFilter("area", event.target.value)}
              />
            </div>

            <div className="space-y-3 border-t border-slate-200 pt-4 dark:border-slate-700">
              <h3 className="text-xs font-semibold text-slate-700 dark:text-slate-200">Savings Balance</h3>
              <div className="grid grid-cols-2 gap-3">
                <Input
                  aria-label="Minimum savings balance"
                  className="h-9 text-xs"
                  type="number"
                  min="0"
                  placeholder="Min"
                  value={filters.minSavings}
                  onChange={(event) => updateFilter("minSavings", event.target.value)}
                />
                <Input
                  aria-label="Maximum savings balance"
                  className="h-9 text-xs"
                  type="number"
                  min="0"
                  placeholder="Max"
                  value={filters.maxSavings}
                  onChange={(event) => updateFilter("maxSavings", event.target.value)}
                />
              </div>
            </div>

            <div className="space-y-3">
              <h3 className="text-xs font-semibold text-slate-700 dark:text-slate-200">Financing Outstanding</h3>
              <div className="grid grid-cols-2 gap-3">
                <Input
                  aria-label="Minimum financing outstanding"
                  className="h-9 text-xs"
                  type="number"
                  min="0"
                  placeholder="Min"
                  value={filters.minFinancing}
                  onChange={(event) => updateFilter("minFinancing", event.target.value)}
                />
                <Input
                  aria-label="Maximum financing outstanding"
                  className="h-9 text-xs"
                  type="number"
                  min="0"
                  placeholder="Max"
                  value={filters.maxFinancing}
                  onChange={(event) => updateFilter("maxFinancing", event.target.value)}
                />
              </div>
            </div>

            <Button type="submit" className="w-full bg-[#D2F55C] font-bold text-[#0C0D19] hover:bg-[#c6e84f]">
              Apply Filter
            </Button>
          </form>
        </Card>

        <section className="min-w-0 space-y-4" aria-labelledby="customer-results-title">
          <Card className="rounded-xl border-0 bg-[#F7F8F6] p-4 shadow-none dark:bg-slate-800/60">
            <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
              <div>
                <h2 id="customer-results-title" className="text-base font-bold text-slate-900 dark:text-white">
                  Members <span className="font-normal text-slate-500">({filteredCustomers.length})</span>
                </h2>
                <p className="mt-1 text-xs text-slate-500 dark:text-slate-400">
                  Browse member profiles, savings, and outstanding financing.
                </p>
              </div>
              <div className="w-full sm:max-w-sm">
                <Input
                  placeholder="Search name, member ID, or phone..."
                  value={search}
                  onChange={(e) => setSearch(e.target.value)}
                  leftIcon={<Search className="h-4 w-4" />}
                />
              </div>
            </div>
          </Card>

          {filteredCustomers.length === 0 ? (
            <Card className="rounded-xl border-0 bg-[#F7F8F6] p-4 shadow-none dark:bg-slate-800/60">
              <EmptyState
                variant="customers"
                title={
                  hasFilters
                    ? "No Members Match Your Filters"
                    : "No Members Enrolled Yet"
                }
                description={
                  search
                    ? `No members found for "${search}". Try adjusting your search or clear the filters.`
                    : hasFilters
                    ? "Try changing or resetting the filters to see more members."
                    : "Start by enrolling your first borrower member with a completed KYC profile."
                }
                actionText={
                  hasFilters
                    ? "Clear Filters"
                    : "+ Enroll New Member"
                }
                onAction={
                  hasFilters
                    ? resetFilters
                    : () => setIsAddModalOpen(true)
                }
                className="border-none bg-transparent shadow-none"
              />
            </Card>
          ) : (
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
              {filteredCustomers.map((cust) => {
                const branch = branches.find((item) => item.id === cust.branchId);
                const loanOutstanding = loans
                  .filter(
                    (loan) =>
                      loan.customerId === cust.id &&
                      (loan.status === "active" || loan.status === "overdue")
                  )
                  .reduce((sum, loan) => sum + loan.outstanding, 0);
                const savings = accounts.find((account) => account.customerId === cust.id);
                const customerStatus = String(cust.status);
                const statusVariant =
                  customerStatus === "active"
                    ? "success"
                    : customerStatus === "blacklisted"
                    ? "destructive"
                    : customerStatus === "overdue"
                    ? "warning"
                    : "secondary";

                return (
                  <Card
                    key={cust.id}
                    className="flex h-full flex-col rounded-xl border-0 bg-[#F7F8F6] p-4 shadow-none dark:bg-slate-800/60"
                  >
                    <div className="flex items-start justify-between gap-3">
                      <div className="flex min-w-0 items-center gap-3">
                        <Avatar className="h-14 w-14 border-2 border-white shadow-sm dark:border-slate-700">
                          <AvatarImage src={cust.avatar} alt={cust.name} loading="lazy" />
                          <AvatarFallback>{getInitials(cust.name)}</AvatarFallback>
                        </Avatar>
                        <div className="min-w-0">
                          <h3 className="truncate text-sm font-bold text-slate-900 dark:text-white">
                            {cust.name}
                          </h3>
                          <p className="mt-0.5 truncate text-[11px] font-mono text-slate-500 dark:text-slate-400">
                            {cust.customerId}
                          </p>
                          {cust.occupation && (
                            <p className="mt-1 truncate text-xs text-slate-600 dark:text-slate-300">
                              {cust.occupation}
                            </p>
                          )}
                        </div>
                      </div>
                      <Badge variant={statusVariant} className="shrink-0 capitalize text-[10px]">
                        {customerStatus}
                      </Badge>
                    </div>

                    <div className="my-4 border-t border-slate-200 dark:border-slate-700" />

                    <div className="grid grid-cols-1 gap-3 text-xs">
                      <div className="flex items-start gap-2">
                        <Phone className="mt-0.5 h-3.5 w-3.5 shrink-0 text-slate-500" />
                        <span className="font-medium text-slate-800 dark:text-slate-200">
                          {cust.phone}
                        </span>
                      </div>
                      <div className="flex items-start gap-2">
                        <MapPin className="mt-0.5 h-3.5 w-3.5 shrink-0 text-slate-500" />
                        <span className="text-slate-600 dark:text-slate-300">
                          {cust.address}
                          <span className="block text-[11px] text-slate-400">
                            {branch?.name || "Main Branch"}
                          </span>
                        </span>
                      </div>
                      <div className="flex items-start gap-2">
                        <UserCheck className="mt-0.5 h-3.5 w-3.5 shrink-0 text-slate-500" />
                        <span className="text-slate-600 dark:text-slate-300">
                          NID: <span className="font-mono">{cust.nid}</span>
                        </span>
                      </div>
                    </div>

                    <div className="mt-4 grid grid-cols-2 gap-3">
                      <div className="rounded-lg bg-white p-3 dark:bg-slate-900">
                        <div className="flex items-center gap-1.5 text-[11px] text-slate-500 dark:text-slate-400">
                          <CreditCard className="h-3.5 w-3.5" />
                          Financing Due
                        </div>
                        <p className="mt-1 text-sm font-bold financial-value text-slate-900 dark:text-white">
                          {loanOutstanding > 0 ? formatCurrency(loanOutstanding) : "—"}
                        </p>
                        {loanOutstanding === 0 && (
                          <p className="mt-0.5 text-[10px] text-slate-400">No active financing</p>
                        )}
                      </div>
                      <div className="rounded-lg bg-white p-3 dark:bg-slate-900">
                        <div className="flex items-center gap-1.5 text-[11px] text-slate-500 dark:text-slate-400">
                          <PiggyBank className="h-3.5 w-3.5" />
                          Savings Vault
                        </div>
                        <p className="mt-1 text-sm font-bold financial-value text-emerald-700 dark:text-emerald-400">
                          {formatCurrency(savings?.balance || 0)}
                        </p>
                      </div>
                    </div>

                    <div className="mt-auto flex justify-end gap-2 pt-4">
                      <Button
                        size="sm"
                        variant="outline"
                        className="h-8 text-xs text-brand-700 border-brand-200 hover:bg-brand-50"
                        onClick={() => setSelectedCustomerIdForCollect(cust.id)}
                      >
                        <HandCoins className="mr-1 h-3.5 w-3.5" />
                        Collect
                      </Button>
                      <Button
                        size="sm"
                        variant="ghost"
                        className="h-8 text-xs"
                        onClick={() => navigate(`/admin/customers/${cust.id}`)}
                      >
                        <Eye className="mr-1 h-3.5 w-3.5" />
                        Profile
                      </Button>
                    </div>
                  </Card>
                );
              })}
            </div>
          )}
        </section>
      </div>

      <CustomerRegistrationWizard open={isAddModalOpen} onClose={() => setIsAddModalOpen(false)} />

      {/* Collection Modal Trigger */}
      <CombinedCollectionModal
        isOpen={!!selectedCustomerIdForCollect}
        onClose={() => setSelectedCustomerIdForCollect(null)}
        preselectedCustomerId={selectedCustomerIdForCollect || undefined}
      />
    </div>
    </ErrorBoundary>
  );
};
