import React, { useEffect, useMemo, useRef, useState } from "react";
import { motion, AnimatePresence } from "framer-motion";
import { Dialog, DialogContent, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Badge } from "@/components/ui/badge";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Avatar, AvatarFallback, AvatarImage } from "@/components/ui/avatar";
import {
  useAuthStore,
  useBranchStore,
  useCollectionStore,
  useCustomerStore,
  useLoanStore,
  useSavingsStore,
} from "@/store";
import type { Collection, Customer, Installment, Loan, PaymentMethod } from "@/types";
import { api } from "@/lib/api";
import { fromMinorUnits, remainingInstallmentMinorUnits, toMinorUnits } from "@/lib/collection-money";
import { formatCurrency, formatDateTime, getInitials } from "@/lib/utils";
import { toast } from "@/components/ui/toast-system";
import { AccountAllocationViz } from "./AccountAllocationViz";
import { ReceiptView } from "./ReceiptView";
import { AlertCircle, Banknote, CheckCircle2, CreditCard, Landmark, Search, Smartphone } from "@/lib/icons";

export interface DueCollectionContext {
  installmentId: string | number;
  installmentNo?: number;
  dueDate?: string;
  expectedAmount?: string | number;
  remainingAmount?: string | number;
  loanId: string | number;
  loanNumber?: string;
  loanOutstanding?: string | number;
  customerId: string | number;
  customerCode?: string;
  customerName: string;
  phone?: string;
  branchId?: string | number;
  branchName?: string;
}

interface CombinedCollectionModalProps {
  isOpen: boolean;
  onClose: () => void;
  preselectedCustomerId?: string;
  dueItem?: DueCollectionContext | null;
}

const getNextInstallment = (installments: Installment[]): Installment | null =>
  [...installments]
    .filter((item) => item.status !== "paid" && remainingInstallmentMinorUnits(item) > 0)
    .sort((a, b) => a.dueDate.localeCompare(b.dueDate) || a.installmentNo - b.installmentNo)[0] ?? null;

const getOpenContracts = (loans: Loan[], customerId: string): Loan[] =>
  loans
    .filter((loan) =>
      String(loan.customerId) === String(customerId) &&
      (loan.status === "active" || loan.status === "overdue") &&
      toMinorUnits(loan.outstanding) > 0
    );

export const CombinedCollectionModal: React.FC<CombinedCollectionModalProps> = ({
  isOpen,
  onClose,
  preselectedCustomerId,
  dueItem,
}) => {
  const user = useAuthStore((state) => state.user);
  const isLive = useAuthStore((state) => state.isLive);
  const backendOnline = useAuthStore((state) => state.backendOnline);
  const customers = useCustomerStore((state) => state.customers);
  const loans = useLoanStore((state) => state.loans);
  const savingsAccounts = useSavingsStore((state) => state.accounts);
  const branches = useBranchStore((state) => state.branches);
  const submitCollection = useCollectionStore((state) => state.submitCollection);

  // Live due rows carry backend IDs that may not exist in the demo seed stores —
  // build a minimal customer/loan context so collection does not depend on them.
  const dueCustomer: Customer | null = useMemo(() => (dueItem
    ? {
        id: String(dueItem.customerId),
        customerId: dueItem.customerCode ?? String(dueItem.customerId),
        name: dueItem.customerName,
        phone: dueItem.phone ?? "",
        nid: null,
        address: "",
        branchId: String(dueItem.branchId ?? ""),
        staffId: "",
        status: "active",
        registeredAt: "",
      }
    : null), [dueItem]);
  const dueLoan: Loan | null = useMemo(() => (dueItem
    ? {
        id: String(dueItem.loanId),
        loanId: dueItem.loanNumber ?? String(dueItem.loanId),
        customerId: String(dueItem.customerId),
        branchId: String(dueItem.branchId ?? ""),
        staffId: "",
        principal: 0,
        serviceCharge: 0,
        totalPayable: Number(dueItem.loanOutstanding ?? dueItem.remainingAmount ?? 0),
        installmentAmount: Number(dueItem.expectedAmount ?? 0),
        frequency: "weekly",
        durationWeeks: 0,
        startDate: "",
        endDate: "",
        disbursedAt: "",
        outstanding: Number(dueItem.loanOutstanding ?? dueItem.remainingAmount ?? 0),
        totalPaid: 0,
        status: "active",
        installments: [],
      }
    : null), [dueItem]);
  const sourceLoans = dueLoan ? [dueLoan] : loans;

  const [step, setStep] = useState<"form" | "confirm" | "success">("form");
  const [searchQuery, setSearchQuery] = useState("");
  const [selectedCustomer, setSelectedCustomer] = useState<Customer | null>(null);
  const [selectedContractId, setSelectedContractId] = useState("");
  const [contractAmountMinor, setContractAmountMinor] = useState(0);
  const [includeSavings, setIncludeSavings] = useState(false);
  const [savingsAmountMinor, setSavingsAmountMinor] = useState(0);
  const [contractSchedule, setContractSchedule] = useState<Installment[]>([]);
  const [scheduleContractId, setScheduleContractId] = useState("");
  const [scheduleLoading, setScheduleLoading] = useState(false);
  const [scheduleError, setScheduleError] = useState("");
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [idempotencyKey, setIdempotencyKey] = useState("");
  const [createdCollection, setCreatedCollection] = useState<Collection | null>(null);

  const isAuthorizedCollector = ["admin", "manager", "staff"].includes(String(user?.role));
  const canUseCollection = isAuthorizedCollector && isLive && backendOnline;
  const paymentMethod: PaymentMethod = "cash";
  const scheduleRequestRef = useRef(0);

  const loadContractSchedule = async (contractId: string) => {
    const requestId = ++scheduleRequestRef.current;
    setContractSchedule([]);
    setScheduleContractId(contractId);
    setScheduleLoading(true);
    setScheduleError("");
    setContractAmountMinor(0);
    try {
      const response = await api.loans.getSchedule(contractId);
      if (!response.success || !Array.isArray(response.data?.installments)) {
        throw new Error(response.message || "The contract schedule is unavailable.");
      }
      if (requestId !== scheduleRequestRef.current) return;
      const installments: Installment[] = response.data.installments.map((item: any) => ({
        id: String(item.id),
        loanId: String(contractId),
        installmentNo: Number(item.installmentNo),
        dueDate: String(item.dueDate),
        expected: Number(item.expected),
        paid: Number(item.paid),
        outstanding: Number(item.remaining ?? item.outstanding ?? 0),
        status: item.status,
        paidAt: item.paidAt,
      }));
      setContractSchedule(installments);
      const preferred = dueItem
        ? installments.find((item) => String(item.id) === String(dueItem.installmentId) && item.status !== "paid")
        : undefined;
      const next = preferred ?? getNextInstallment(installments);
      setContractAmountMinor(next ? remainingInstallmentMinorUnits(next) : 0);
    } catch (error) {
      if (requestId === scheduleRequestRef.current) {
        setScheduleError(error instanceof Error ? error.message : "The contract schedule is unavailable.");
      }
    } finally {
      if (requestId === scheduleRequestRef.current) setScheduleLoading(false);
    }
  };

  const resetState = () => {
    scheduleRequestRef.current += 1;
    setStep("form");
    setSearchQuery("");
    setSelectedCustomer(null);
    setSelectedContractId("");
    setContractAmountMinor(0);
    setIncludeSavings(false);
    setSavingsAmountMinor(0);
    setContractSchedule([]);
    setScheduleContractId("");
    setScheduleLoading(false);
    setScheduleError("");
    setIsSubmitting(false);
    setIdempotencyKey("");
    setCreatedCollection(null);
  };

  const selectCustomer = (customer: Customer) => {
    const contracts = getOpenContracts(sourceLoans, customer.id);
    const firstContract = contracts[0] ?? null;
    setSelectedCustomer(customer);
    setSearchQuery("");
    setSelectedContractId(firstContract?.id ?? "");
    setIncludeSavings(false);
    setSavingsAmountMinor(0);
    setStep("form");
    setIdempotencyKey("");
    if (firstContract) void loadContractSchedule(firstContract.id);
    else {
      setContractSchedule([]);
      setScheduleContractId("");
      setContractAmountMinor(0);
    }
  };

  useEffect(() => {
    if (!isOpen) {
      resetState();
      return;
    }
    if (dueItem && dueCustomer) {
      selectCustomer(dueCustomer);
      return;
    }
    if (preselectedCustomerId) {
      const customer = customers.find((item) => String(item.id) === String(preselectedCustomerId));
      if (customer) selectCustomer(customer);
      else resetState();
    } else {
      resetState();
    }
  }, [isOpen, preselectedCustomerId, dueItem, dueCustomer]);

  const customerLoans = selectedCustomer
    ? sourceLoans.filter((loan) => String(loan.customerId) === String(selectedCustomer.id))
    : [];
  const openContracts = selectedCustomer ? getOpenContracts(sourceLoans, selectedCustomer.id) : [];
  const activeContract = openContracts.find((loan) => String(loan.id) === String(selectedContractId)) ?? null;
  const preferredInstallment = dueItem
    ? contractSchedule.find((item) => String(item.id) === String(dueItem.installmentId) && item.status !== "paid")
    : undefined;
  const nextInstallment = scheduleContractId === selectedContractId
    ? (preferredInstallment ?? getNextInstallment(contractSchedule))
    : null;
  const savingsAccount = selectedCustomer
    ? savingsAccounts.find((account) => String(account.customerId) === String(selectedCustomer.id)) ?? null
    : null;
  const assignedBranch = selectedCustomer
    ? branches.find((branch) => String(branch.id) === String(selectedCustomer.branchId))
    : null;

  const currentInstallmentMinor = nextInstallment ? remainingInstallmentMinorUnits(nextInstallment) : 0;
  const totalOutstandingMinor = openContracts.reduce((sum, loan) => sum + toMinorUnits(loan.outstanding), 0);
  const totalPreviouslyCollectedMinor = customerLoans.reduce((sum, loan) => sum + toMinorUnits(loan.totalPaid), 0);
  const nextDueContract = nextInstallment ? { installment: nextInstallment } : null;
  const contractAmount = fromMinorUnits(contractAmountMinor);
  const savingsAmount = fromMinorUnits(savingsAmountMinor);
  const totalAmount = fromMinorUnits(contractAmountMinor + savingsAmountMinor);
  const amountExceedsDue = contractAmountMinor > currentInstallmentMinor;

  const validationMessage = (() => {
    if (!canUseCollection) return null;
    if (!selectedCustomer) return "Select a customer to continue.";
    if (openContracts.length === 0) return "This customer has no active financing contract with an outstanding balance.";
    if (scheduleLoading) return "Loading the selected contract schedule…";
    if (scheduleError) return scheduleError;
    if (!activeContract || !nextInstallment) return "No unpaid scheduled amount is available for this contract.";
    if (contractAmountMinor <= 0) return "Enter a contractual payment amount greater than zero.";
    if (amountExceedsDue) return `The amount cannot exceed this scheduled balance of ${formatCurrency(fromMinorUnits(currentInstallmentMinor))}.`;
    if (savingsAmountMinor > 0 && !savingsAccount) return "An active savings account is required for an optional deposit.";
    return null;
  })();
  const isInvalid =
    !canUseCollection || !selectedCustomer || !activeContract || !nextInstallment ||
    contractAmountMinor <= 0 || amountExceedsDue ||
    (savingsAmountMinor > 0 && !savingsAccount) || contractAmountMinor + savingsAmountMinor <= 0;

  const handleSelectContract = (contractId: string) => {
    const contract = openContracts.find((loan) => String(loan.id) === String(contractId));
    setSelectedContractId(contract?.id ?? "");
    if (contract) void loadContractSchedule(contract.id);
  };

  const handleReview = () => {
    if (isInvalid) return;
    setIdempotencyKey(crypto.randomUUID());
    setStep("confirm");
  };

  const handleConfirmSubmit = async () => {
    if (isSubmitting || isInvalid || !selectedCustomer || !activeContract || !nextInstallment || !idempotencyKey) return;
    setIsSubmitting(true);
    try {
      const collection = await submitCollection({
        customerId: selectedCustomer.id,
        loanId: activeContract.id,
        installmentId: nextInstallment.id,
        savingsAccountId: savingsAmountMinor > 0 ? savingsAccount?.id ?? "" : "",
        loanAmount: contractAmount,
        savingsAmount,
        paymentMethod,
        idempotencyKey,
      });
      setCreatedCollection(collection);
      setStep("success");
      toast.success(
        `Collected ${formatCurrency(collection.totalAmount)} successfully`,
        `Receipt ${collection.receiptNo} recorded for ${selectedCustomer.name}.`
      );
    } catch (error) {
      toast.error(
        "Collection was not recorded",
        error instanceof Error ? error.message : "The server could not confirm this collection. Retry safely or contact support."
      );
    } finally {
      setIsSubmitting(false);
    }
  };

  const closeModal = () => {
    if (isSubmitting) return;
    resetState();
    onClose();
  };

  const filteredCustomers = customers.filter((customer) => {
    const query = searchQuery.trim().toLowerCase();
    return !query || [customer.name, customer.customerId, customer.phone].some((value) => value.toLowerCase().includes(query));
  });
  const receiptLoan = createdCollection
    ? sourceLoans.find((loan) => String(loan.id) === String(createdCollection.loanId)) ?? activeContract
    : activeContract;

  return (
    <Dialog open={isOpen} onOpenChange={(open) => { if (!open && !isSubmitting) closeModal(); }}>
      <DialogContent className="w-[calc(100vw-1rem)] max-w-4xl max-h-[92vh] overflow-y-auto rounded-2xl p-4 sm:p-6">
        <DialogHeader className="pr-8">
          <DialogTitle className="text-xl font-extrabold text-[#0C0D19] dark:text-white">Collect Customer Payment</DialogTitle>
        </DialogHeader>

        {!canUseCollection ? (
          <div className="space-y-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950/30 dark:text-amber-200">
            <div className="flex items-start gap-2">
              <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" />
              <p>{!isAuthorizedCollector
                ? "Collection is available only to authorized branch staff."
                : "A live backend connection is required. No payment will be recorded in demo or offline mode."}</p>
            </div>
            <Button variant="outline" onClick={closeModal}>Close</Button>
          </div>
        ) : (
          <AnimatePresence mode="wait">
            {step === "form" && (
              <motion.div key="form" initial={{ opacity: 0, y: 8 }} animate={{ opacity: 1, y: 0 }} exit={{ opacity: 0, y: -8 }} className="space-y-4">
                {!selectedCustomer ? (
                  <div className="space-y-3">
                    <label className="text-xs font-bold uppercase tracking-wider text-slate-500" htmlFor="collection-customer-search">Select Customer</label>
                    <Input
                      id="collection-customer-search"
                      placeholder="Search name, customer reference, or phone"
                      value={searchQuery}
                      onChange={(event) => setSearchQuery(event.target.value)}
                      leftIcon={<Search className="h-4 w-4" />}
                    />
                    <div className="max-h-64 divide-y divide-slate-100 overflow-y-auto rounded-xl border border-slate-200 dark:divide-slate-800 dark:border-slate-800">
                      {filteredCustomers.length === 0 ? (
                        <p className="p-5 text-center text-sm text-slate-500">No customers match this search.</p>
                      ) : filteredCustomers.slice(0, 8).map((customer) => {
                        const contracts = getOpenContracts(loans, customer.id);
                        const outstanding = contracts.reduce((sum, loan) => sum + toMinorUnits(loan.outstanding), 0);
                        return (
                          <button
                            key={customer.id}
                            type="button"
                            onClick={() => selectCustomer(customer)}
                            className="flex w-full items-center justify-between gap-3 p-3 text-left transition-colors hover:bg-[#F2F3FF] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#AFB7FF]"
                          >
                            <span className="flex min-w-0 items-center gap-3">
                              <Avatar className="h-10 w-10">
                                <AvatarImage src={customer.avatar} alt="" />
                                <AvatarFallback className="bg-[#AFB7FF] text-sm font-bold text-[#0C0D19]">{getInitials(customer.name)}</AvatarFallback>
                              </Avatar>
                              <span className="min-w-0">
                                <span className="block truncate text-sm font-bold text-slate-900 dark:text-white">{customer.name}</span>
                                <span className="block truncate text-xs text-slate-500">{customer.customerId} · {customer.phone}</span>
                              </span>
                            </span>
                            <span className="shrink-0 text-right">
                              <span className="block text-[11px] text-slate-500">Outstanding</span>
                              <span className="block text-sm font-bold financial-value text-[#0C0D19] dark:text-white">
                                {formatCurrency(fromMinorUnits(outstanding))}
                              </span>
                              <span className="block text-[10px] text-slate-500">{contracts.length} open contract(s)</span>
                            </span>
                          </button>
                        );
                      })}
                    </div>
                  </div>
                ) : (
                  <>
                    <Card className="rounded-2xl border-slate-200/80 shadow-none">
                      <CardContent className="space-y-4 p-4 sm:p-5">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                          <div className="flex min-w-0 items-center gap-3">
                            <Avatar className="h-12 w-12">
                              <AvatarImage src={selectedCustomer.avatar} alt="" />
                              <AvatarFallback className="bg-[#AFB7FF] font-bold text-[#0C0D19]">{getInitials(selectedCustomer.name)}</AvatarFallback>
                            </Avatar>
                            <div className="min-w-0">
                              <div className="flex flex-wrap items-center gap-2">
                                <h2 className="text-base font-extrabold text-slate-900 dark:text-white">{selectedCustomer.name}</h2>
                                <Badge variant="outline" className="border-transparent bg-[#F2F3FF] text-[#0C0D19]">{selectedCustomer.customerId}</Badge>
                                <Badge variant={selectedCustomer.status === "active" ? "success" : "secondary"} className="capitalize">{selectedCustomer.status}</Badge>
                              </div>
                              <p className="mt-1 truncate text-xs text-slate-500 dark:text-slate-400">{selectedCustomer.phone}</p>
                              <p className="truncate text-xs text-slate-500 dark:text-slate-400">{assignedBranch?.name ?? "Branch unavailable"}</p>
                            </div>
                          </div>
                          {!dueItem && <Button size="sm" variant="outline" onClick={() => {
                            setSelectedCustomer(null);
                            setSelectedContractId("");
                            setContractAmountMinor(0);
                            setIncludeSavings(false);
                            setSavingsAmountMinor(0);
                            setStep("form");
                          }}>Change Customer</Button>}
                        </div>

                        <div className="grid grid-cols-1 gap-3 border-t border-slate-100 pt-4 sm:grid-cols-3 dark:border-slate-800">
                          <div className="rounded-xl bg-[#F7F8F6] p-3">
                            <p className="text-[11px] text-slate-500">Outstanding contractual obligations</p>
                            <p className="mt-1 text-lg font-extrabold financial-value text-[#0C0D19] dark:text-white">{formatCurrency(fromMinorUnits(totalOutstandingMinor))}</p>
                          </div>
                          <div className="rounded-xl bg-[#F7F8F6] p-3">
                            <p className="text-[11px] text-slate-500">Selected contract due</p>
                            <p className="mt-1 text-lg font-extrabold financial-value text-[#0C0D19] dark:text-white">
                              {nextDueContract ? formatCurrency(fromMinorUnits(remainingInstallmentMinorUnits(nextDueContract.installment))) : "—"}
                            </p>
                            <p className="text-[10px] text-slate-500">{nextDueContract ? formatDateTime(nextDueContract.installment.dueDate) : "No scheduled amount"}</p>
                          </div>
                          <div className="rounded-xl bg-[#F7F8F6] p-3">
                            <p className="text-[11px] text-slate-500">Previously collected</p>
                            <p className="mt-1 text-lg font-extrabold financial-value text-[#0C0D19] dark:text-white">{formatCurrency(fromMinorUnits(totalPreviouslyCollectedMinor))}</p>
                          </div>
                        </div>
                      </CardContent>
                    </Card>

                    {openContracts.length > 0 ? (
                      <>
                        <Card className="rounded-2xl border-slate-200/80 shadow-none">
                          <CardHeader className="pb-2">
                            <CardTitle className="flex items-center gap-2 text-sm font-bold"><Landmark className="h-4 w-4 text-slate-500" />Payment Allocation</CardTitle>
                          </CardHeader>
                          <CardContent className="space-y-4">
                            {openContracts.length > 1 && (
                              <div className="space-y-1.5">
                                <label htmlFor="collection-contract" className="text-xs font-semibold text-slate-600 dark:text-slate-300">Financing contract</label>
                                <select
                                  id="collection-contract"
                                  value={selectedContractId}
                                  onChange={(event) => handleSelectContract(event.target.value)}
                                  className="h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm text-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#AFB7FF] dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100"
                                >
                                  {openContracts.map((contract) => <option key={contract.id} value={contract.id}>{contract.loanId} · {contract.status}</option>)}
                                </select>
                              </div>
                            )}

                            {scheduleLoading && <p className="text-sm text-slate-500">Loading contract schedule…</p>}
                            {!scheduleLoading && scheduleError && <p role="alert" className="text-sm text-rose-700">{scheduleError}</p>}
                            {!scheduleLoading && !scheduleError && activeContract && !nextInstallment && (
                              <p className="text-sm text-slate-500">No unpaid scheduled amount is available for this contract.</p>
                            )}
                            {activeContract && nextInstallment && (
                              <>
                                <div className="rounded-xl bg-[#F2F3FF] p-3.5">
                                  <div className="flex flex-wrap items-start justify-between gap-2">
                                    <div>
                                      <p className="text-[11px] font-semibold uppercase tracking-wide text-slate-600">Financing contract</p>
                                      <p className="mt-1 font-bold text-slate-900 dark:text-white">{activeContract.loanId}</p>
                                    </div>
                                    <Badge variant="outline" className="border-transparent bg-white text-slate-700 capitalize">{activeContract.status}</Badge>
                                  </div>
                                  <div className="mt-3 grid grid-cols-2 gap-3 text-xs sm:grid-cols-3">
                                    <div><p className="text-slate-500">Original financing amount</p><p className="mt-1 font-bold financial-value">{formatCurrency(activeContract.principal)}</p></div>
                                    <div><p className="text-slate-500">Outstanding</p><p className="mt-1 font-bold financial-value">{formatCurrency(activeContract.outstanding)}</p></div>
                                    <div><p className="text-slate-500">Previously collected</p><p className="mt-1 font-bold financial-value">{formatCurrency(activeContract.totalPaid)}</p></div>
                                    <div><p className="text-slate-500">Scheduled payment due</p><p className="mt-1 font-bold financial-value">{formatCurrency(fromMinorUnits(currentInstallmentMinor))}</p></div>
                                    <div><p className="text-slate-500">Due date</p><p className="mt-1 font-semibold">{formatDateTime(nextInstallment.dueDate)}</p></div>
                                    <div><p className="text-slate-500">Instalment</p><p className="mt-1 font-semibold">#{nextInstallment.installmentNo}</p></div>
                                  </div>
                                </div>

                                <div className={`grid grid-cols-1 gap-3 ${savingsAccount ? "lg:grid-cols-2" : ""}`}>
                                  <div className={`space-y-3 rounded-xl border p-4 ${amountExceedsDue ? "border-rose-300 bg-rose-50/50" : "border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900"}`}>
                                    <div className="flex items-start justify-between gap-3">
                                      <div>
                                        <label htmlFor="contract-payment-amount" className="text-sm font-bold text-slate-800 dark:text-slate-100">Contractual payment</label>
                                        <p className="mt-0.5 text-[11px] text-slate-500">Remaining scheduled amount: {formatCurrency(fromMinorUnits(currentInstallmentMinor))}</p>
                                      </div>
                                      <Button size="sm" variant="outline" className="h-8 shrink-0 border-[#AFB7FF] text-xs hover:bg-[#F2F3FF]" onClick={() => setContractAmountMinor(currentInstallmentMinor)}>
                                        Pay scheduled amount
                                      </Button>
                                    </div>
                                    <Input
                                      id="contract-payment-amount"
                                      type="number"
                                      min="0"
                                      max={fromMinorUnits(currentInstallmentMinor)}
                                      step="0.01"
                                      inputMode="decimal"
                                      value={contractAmountMinor ? fromMinorUnits(contractAmountMinor).toFixed(2) : ""}
                                      onChange={(event) => setContractAmountMinor(Math.max(0, toMinorUnits(event.target.value)))}
                                      className="h-12 text-xl font-extrabold financial-value text-[#0C0D19] focus-visible:ring-[#AFB7FF] dark:text-white"
                                      placeholder="0.00"
                                    />
                                    <div className="flex justify-between text-[11px] text-slate-500">
                                      <span>Projected outstanding after collection</span>
                                      <span className="font-semibold financial-value text-slate-800 dark:text-slate-200">
                                        {formatCurrency(fromMinorUnits(Math.max(0, toMinorUnits(activeContract.outstanding) - contractAmountMinor)))}
                                      </span>
                                    </div>
                                    {amountExceedsDue && <p className="text-xs font-semibold text-rose-700">Amount exceeds the remaining scheduled balance.</p>}
                                  </div>

                                  {savingsAccount && (
                                    <div className="space-y-3 rounded-xl border border-slate-200 p-4 dark:border-slate-800">
                                      <label className="flex cursor-pointer items-start gap-2.5">
                                        <input
                                          type="checkbox"
                                          checked={includeSavings}
                                          onChange={(event) => {
                                            setIncludeSavings(event.target.checked);
                                            if (!event.target.checked) setSavingsAmountMinor(0);
                                          }}
                                          className="mt-0.5 h-4 w-4 accent-[#96C202]"
                                        />
                                        <span>
                                          <span className="block text-sm font-bold text-slate-800 dark:text-slate-100">Add optional savings deposit</span>
                                          <span className="block text-[11px] text-slate-500">Separate from the contractual payment · Balance {formatCurrency(savingsAccount.balance)}</span>
                                        </span>
                                      </label>
                                      {includeSavings && (
                                        <>
                                          <Input
                                            id="optional-savings-amount"
                                            aria-label="Optional savings deposit amount"
                                            type="number"
                                            min="0"
                                            step="0.01"
                                            inputMode="decimal"
                                            value={savingsAmountMinor ? fromMinorUnits(savingsAmountMinor).toFixed(2) : ""}
                                            onChange={(event) => setSavingsAmountMinor(Math.max(0, toMinorUnits(event.target.value)))}
                                            className="h-12 text-xl font-extrabold financial-value text-[#0C0D19] focus-visible:ring-[#AFB7FF] dark:text-white"
                                            placeholder="0.00"
                                          />
                                          <div className="flex justify-between text-[11px] text-slate-500">
                                            <span>Projected savings balance</span>
                                            <span className="font-semibold financial-value text-slate-800 dark:text-slate-200">
                                              {formatCurrency(fromMinorUnits(toMinorUnits(savingsAccount.balance) + savingsAmountMinor))}
                                            </span>
                                          </div>
                                        </>
                                      )}
                                    </div>
                                  )}
                                </div>
                              </>
                            )}
                          </CardContent>
                        </Card>

                        {activeContract && nextInstallment && !scheduleLoading && <section className="space-y-2">
                          <h3 className="text-xs font-bold uppercase tracking-wider text-slate-500">Payment method</h3>
                          <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                            <div aria-pressed="true" className="flex items-center gap-2 rounded-xl border border-[#AFB7FF] bg-[#F2F3FF] p-3 text-sm font-semibold text-[#0C0D19]">
                              <Banknote className="h-4 w-4" /> Cash <CheckCircle2 className="ml-auto h-4 w-4" />
                            </div>
                            <div aria-disabled="true" className="flex items-center gap-2 rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm text-slate-400 dark:border-slate-800 dark:bg-slate-900">
                              <Smartphone className="h-4 w-4" /> Zaad / eDahab <span className="ml-auto text-[10px]">Not configured</span>
                            </div>
                            <div aria-disabled="true" className="flex items-center gap-2 rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm text-slate-400 dark:border-slate-800 dark:bg-slate-900">
                              <CreditCard className="h-4 w-4" /> Bank transfer <span className="ml-auto text-[10px]">Not configured</span>
                            </div>
                          </div>
                          <p className="text-[11px] text-slate-500">Additional methods and their required references are unavailable until the organization exposes payment-method configuration.</p>
                        </section>}

                        {activeContract && nextInstallment && !scheduleLoading && <AccountAllocationViz
                          contractReference={activeContract?.loanId ?? ""}
                          contractAmount={contractAmount}
                          contractBalanceBefore={activeContract?.outstanding ?? 0}
                          savingsAmount={savingsAmount}
                          savingsBalanceBefore={savingsAccount?.balance ?? 0}
                          totalAmount={totalAmount}
                        />}
                      </>
                    ) : (
                      <div className="rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300">
                        No active financing contract with an unpaid scheduled amount is available for collection.
                      </div>
                    )}

                    {validationMessage && (
                      <div role="alert" className="flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900 dark:border-amber-900 dark:bg-amber-950/30 dark:text-amber-200">
                        <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" /> <span>{validationMessage}</span>
                      </div>
                    )}
                    <div className="flex flex-col gap-3 border-t border-slate-200 pt-4 sm:flex-row sm:items-center sm:justify-between dark:border-slate-800">
                      <div>
                        <p className="text-xs text-slate-500">Total to collect</p>
                        <p className="text-2xl font-extrabold financial-value text-[#0C0D19] dark:text-white">{formatCurrency(totalAmount)}</p>
                      </div>
                      <div className="flex gap-2">
                        <Button variant="outline" onClick={closeModal}>Cancel</Button>
                        <Button disabled={isInvalid} onClick={handleReview} className="bg-[#D2F55C] font-bold text-[#0C0D19] hover:bg-[#C6E643] focus-visible:ring-[#AFB7FF]">
                          Review &amp; Collect Payment
                        </Button>
                      </div>
                    </div>
                  </>
                )}
              </motion.div>
            )}

            {step === "confirm" && selectedCustomer && activeContract && nextInstallment && (
              <motion.div key="confirm" initial={{ opacity: 0, y: 8 }} animate={{ opacity: 1, y: 0 }} exit={{ opacity: 0, y: -8 }} className="space-y-4">
                <div className="flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900 dark:border-amber-900 dark:bg-amber-950/30 dark:text-amber-200">
                  <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" />
                  <p>Confirm the customer and allocation before posting. Posted records cannot be edited; any correction requires an authorized reversal.</p>
                </div>
                <Card className="rounded-2xl border-slate-200/80 shadow-none">
                  <CardContent className="space-y-3 p-4">
                    <div className="flex justify-between gap-3 border-b border-slate-100 pb-3 text-sm dark:border-slate-800"><span className="text-slate-500">Customer</span><span className="text-right font-bold">{selectedCustomer.name} · {selectedCustomer.customerId}</span></div>
                    <div className="flex justify-between gap-3 text-sm"><span className="text-slate-500">Contract</span><span className="text-right font-semibold">{activeContract.loanId} · instalment #{nextInstallment.installmentNo}</span></div>
                    <div className="flex justify-between gap-3 text-sm"><span className="text-slate-500">Payment method</span><span className="font-semibold">Cash</span></div>
                    <div className="flex justify-between gap-3 text-sm"><span className="text-slate-500">Contractual payment</span><span className="font-bold financial-value">{formatCurrency(contractAmount)}</span></div>
                    {savingsAmountMinor > 0 && <div className="flex justify-between gap-3 text-sm"><span className="text-slate-500">Optional savings deposit</span><span className="font-bold financial-value">{formatCurrency(savingsAmount)}</span></div>}
                    <div className="flex justify-between gap-3 border-t border-slate-200 pt-3 text-base dark:border-slate-700"><span className="font-bold">Total amount</span><span className="font-extrabold financial-value">{formatCurrency(totalAmount)}</span></div>
                  </CardContent>
                </Card>
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                  <Button variant="outline" onClick={() => setStep("form")} disabled={isSubmitting}>Back / Edit</Button>
                  <Button onClick={handleConfirmSubmit} disabled={isSubmitting} isLoading={isSubmitting} className="bg-[#D2F55C] font-bold text-[#0C0D19] hover:bg-[#C6E643] focus-visible:ring-[#AFB7FF]">
                    Confirm &amp; Collect {formatCurrency(totalAmount)}
                  </Button>
                </div>
              </motion.div>
            )}

            {step === "success" && createdCollection && selectedCustomer && (
              <motion.div key="success" initial={{ opacity: 0, y: 8 }} animate={{ opacity: 1, y: 0 }} exit={{ opacity: 0, y: -8 }} className="space-y-4">
                <div className="flex items-center gap-3 rounded-xl border border-[#D2F55C] bg-[#F7FCE4] p-3.5 text-sm text-[#0C0D19]">
                  <CheckCircle2 className="h-5 w-5 shrink-0" />
                  <div><p className="font-bold">Payment recorded</p><p className="text-xs">Receipt {createdCollection.receiptNo} was confirmed by the server.</p></div>
                </div>
                <ReceiptView collection={createdCollection} customer={selectedCustomer} loan={receiptLoan ?? undefined} savingsAccount={savingsAccount ?? undefined} onClose={closeModal} />
              </motion.div>
            )}
          </AnimatePresence>
        )}
      </DialogContent>
    </Dialog>
  );
};
