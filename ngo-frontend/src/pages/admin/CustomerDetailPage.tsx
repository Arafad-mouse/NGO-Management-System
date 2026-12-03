import React, { useState } from "react";
import { useParams, useNavigate } from "react-router-dom";
import {
  useCustomerStore,
  useLoanStore,
  useSavingsStore,
  useCollectionStore,
  useBranchStore,
  useStaffStore,
  useAuditStore,
  useAuthStore,
} from "@/store";
import { formatCurrency, formatDateTime, getInitials } from "@/lib/utils";
import type { Collection } from "@/types";
import { Avatar, AvatarFallback, AvatarImage } from "@/components/ui/avatar";
import { Card, CardHeader, CardTitle, CardContent } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Badge } from "@/components/ui/badge";
import { Tabs, TabsList, TabsTrigger, TabsContent } from "@/components/ui/tabs";
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import {
  ArrowLeft,
  HandCoins,
  CreditCard,
  PiggyBank,
  FileText,
  Calendar,
  ShieldCheck,
  Printer,
  Plus,
  Eye,
  Edit2,
  Trash2,
} from "@/lib/icons";
import { CombinedCollectionModal } from "@/components/collection/CombinedCollectionModal";
import { ReceiptView } from "@/components/collection/ReceiptView";
import { toast } from "@/components/ui/toast-system";
import { ErrorBoundary } from "@/components/ui/error-state";

const ProfileFact = ({ label, value }: { label: string; value?: string | null }) => value
  ? <div className="flex items-start justify-between gap-3 py-2 text-xs">
      <span className="text-slate-500 dark:text-slate-400">{label}</span>
      <span className="max-w-[65%] text-right font-medium text-slate-800 dark:text-slate-200 break-words">{value}</span>
    </div>
  : null;

const profileTabClass = "data-[state=active]:bg-[#AFB7FF] data-[state=active]:text-[#0C0D19] dark:data-[state=active]:bg-[#AFB7FF] dark:data-[state=active]:text-[#0C0D19]";

export const CustomerDetailPage: React.FC = () => {
  const { id } = useParams<{ id: string }>();
  const navigate = useNavigate();

  const { customers, updateCustomer } = useCustomerStore();
  const { loans } = useLoanStore();
  const { accounts, deposit } = useSavingsStore();
  const { collections } = useCollectionStore();
  const { branches } = useBranchStore();
  const { staff } = useStaffStore();
  const user = useAuthStore((state) => state.user);
  const canManage = user?.role === "admin" || user?.role === "staff";

  const [isCollectModalOpen, setIsCollectModalOpen] = useState(false);
  const [isDepositModalOpen, setIsDepositModalOpen] = useState(false);
  const [isEditModalOpen, setIsEditModalOpen] = useState(false);
  const [depositAmount, setDepositAmount] = useState<number>(0);
  const [depositNote, setDepositNote] = useState("Customer savings deposit");
  const [selectedReceiptForView, setSelectedReceiptForView] = useState<Collection | null>(null);

  // Edit Customer Form State
  const [editFormData, setEditFormData] = useState({
    name: "",
    phone: "",
    nid: "",
    address: "",
    occupation: "",
    guarantorName: "",
    guarantorPhone: "",
    branchId: "",
  });

  const customer = customers.find((c) => String(c.id) === String(id) || c.customerId === id);
  if (!customer) {
    return (
      <div className="p-8 text-center space-y-4">
        <h2 className="text-xl font-bold">Customer Not Found</h2>
        <Button onClick={() => navigate("/admin/customers")}>
          Back to Customers
        </Button>
      </div>
    );
  }

  const branch = branches.find((b) => String(b.id) === String(customer.branchId));
  const assignedStaff = staff.find((member) => String(member.id) === String(customer.staffId));
  const custLoans = loans.filter((l) => String(l.customerId) === String(customer.id));
  const openFinancing = custLoans.filter((loan) => loan.status === "active" || loan.status === "overdue");
  const activeLoan = openFinancing[0];
  const savings = accounts.find((a) => String(a.customerId) === String(customer.id));
  const custCollections = collections.filter((c) => String(c.customerId) === String(customer.id));
  const financedContracts = custLoans.filter((loan) => loan.status !== "pending" && loan.status !== "cancelled");
  const financingOutstanding = openFinancing.reduce((total, loan) => total + Number(loan.outstanding || 0), 0);
  const totalFinanced = financedContracts.reduce((total, loan) => total + Number(loan.principal || 0), 0);
  const totalCollected = custCollections.reduce((total, collection) => total + Number(collection.totalAmount || 0), 0);
  const financingCollected = custCollections.reduce((total, collection) => total + Number(collection.loanAmount || 0), 0);
  const savingsTransactions = savings?.transactions || [];
  const today = new Date();
  today.setHours(0, 0, 0, 0);
  const upcomingObligations = openFinancing
    .flatMap((loan) => (loan.installments || [])
      .filter((installment) => installment.status !== "paid" && installment.status !== "overdue" && new Date(`${installment.dueDate}T00:00:00`) >= today)
      .map((installment) => ({ loan, installment })))
    .sort((a, b) => new Date(a.installment.dueDate).getTime() - new Date(b.installment.dueDate).getTime())
    .slice(0, 5);
  const activity = [
    ...(customer.registeredAt ? [{
      id: `registered-${customer.id}`,
      title: "Customer registered",
      detail: customer.customerId,
      date: customer.registeredAt,
      actor: undefined as string | undefined,
    }] : []),
    ...custLoans.filter((loan) => loan.disbursedAt).map((loan) => ({
      id: `financing-${loan.id}`,
      title: "Financing disbursed",
      detail: `${loan.loanId} · ${formatCurrency(loan.principal)}`,
      date: loan.disbursedAt,
      actor: staff.find((member) => String(member.id) === String(loan.staffId))?.name,
    })),
    ...custCollections.map((collection) => ({
      id: `collection-${collection.id}`,
      title: "Payment collected",
      detail: `${collection.receiptNo} · ${formatCurrency(collection.totalAmount)}`,
      date: collection.collectedAt,
      actor: staff.find((member) => String(member.id) === String(collection.staffId))?.name,
    })),
    ...savingsTransactions.map((transaction) => ({
      id: `savings-${transaction.id}`,
      title: transaction.type === "deposit" ? "Savings deposit" : "Savings withdrawal",
      detail: `${formatCurrency(transaction.amount)} · ${transaction.note}`,
      date: transaction.date,
      actor: undefined as string | undefined,
    })),
  ].sort((a, b) => new Date(b.date).getTime() - new Date(a.date).getTime());
  const canCollect = canManage && customer.status === "active" && openFinancing.length > 0;
  const maskedIdentity = customer.nid
    ? `${"*".repeat(Math.max(customer.nid.length - 4, 0))}${customer.nid.slice(-4)}`
    : null;

  const handleDepositSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    if (!canManage || !savings || depositAmount <= 0) return;
    deposit(savings.id, depositAmount, depositNote);
    setIsDepositModalOpen(false);
  };

  const handleStartEdit = () => {
    if (!canManage) return;
    setEditFormData({
      name: customer.name,
      phone: customer.phone,
      nid: customer.nid ?? "",
      address: customer.address,
      occupation: customer.occupation || "",
      guarantorName: customer.guarantorName || "",
      guarantorPhone: customer.guarantorPhone || "",
      branchId: customer.branchId,
    });
    setIsEditModalOpen(true);
  };

  const handleEditSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    await updateCustomer(customer.id, {
      name: editFormData.name.trim(),
      phone: editFormData.phone.trim(),
      nid: editFormData.nid.trim(),
      address: editFormData.address.trim(),
      occupation: editFormData.occupation.trim(),
      guarantorName: editFormData.guarantorName.trim() || undefined,
      guarantorPhone: editFormData.guarantorPhone.trim() || undefined,
      branchId: editFormData.branchId,
    });

    useAuditStore.getState().logActivity({
      action: "SETTINGS_UPDATED",
      actionTitle: "Customer Profile Updated",
      actorName: user?.name || "System",
      actorRole: user?.role || "system",
      branchName: branch?.name || "Unassigned",
      targetEntity: `Customer: ${editFormData.name}`,
      targetId: customer.customerId,
      details: "Updated customer contact, identity, and address information.",
      status: "success",
    });

    setIsEditModalOpen(false);
    toast.success("Member Profile Updated", `Saved changes for ${editFormData.name}.`);
  };

  const handleDeactivateCustomer = () => {
    if (!canManage) return;
    if (financingOutstanding > 0) {
      toast.error(
        "Cannot Deactivate Customer",
        `This customer has an outstanding contract balance of ${formatCurrency(financingOutstanding)}. Settle it before deactivation.`
      );
      return;
    }

    if (window.confirm(`Deactivate customer ${customer.name} (${customer.customerId})?`)) {
      updateCustomer(customer.id, { status: "inactive" });
      toast.info("Customer Deactivated", `${customer.name} marked as inactive.`);
    }
  };

  return (
    <ErrorBoundary fallbackTitle="Customer Profile Error">
      <div className="space-y-6 animate-fade-in pb-16">
        {/* Back button and top actions */}
        <div className="flex flex-col gap-3 rounded-xl bg-[#FDFDFD] px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
          <button
            onClick={() => navigate("/admin/customers")}
            className="inline-flex items-center gap-2 text-sm font-semibold text-slate-700 hover:text-[#0C0D19] dark:text-slate-200 dark:hover:text-[#AFB7FF]"
          >
            <ArrowLeft className="h-5 w-5" /> Back to Customers
          </button>

          <div className="flex flex-wrap items-center gap-2">
            {canManage && <Button
              size="sm"
              variant="outline"
              onClick={handleStartEdit}
              className="gap-1.5 text-xs border-slate-300 hover:bg-[#F2F3FF] dark:border-slate-700"
            >
              <Edit2 className="h-3.5 w-3.5" /> Edit Profile
            </Button>}
            {canManage && customer.status === "active" && <Button
              size="sm"
              variant="outline"
              onClick={handleDeactivateCustomer}
              className="gap-1.5 text-xs text-rose-600 hover:bg-rose-50 border-rose-200 dark:border-rose-900"
            >
              <Trash2 className="h-3.5 w-3.5" /> Deactivate Customer
            </Button>}
            <Button
              size="sm"
              variant="outline"
              onClick={() => window.print()}
              className="gap-1.5 no-print text-xs"
            >
              <Printer className="h-3.5 w-3.5" /> Print Customer Statement
            </Button>
            {canCollect && <Button
              size="sm"
              variant="default"
              onClick={() => setIsCollectModalOpen(true)}
              className="gap-1.5 bg-[#D2F55C] hover:bg-[#C6E643] text-[#0C0D19] focus-visible:ring-[#AFB7FF] font-semibold shadow-xs text-xs"
            >
              <HandCoins className="h-4 w-4" /> Collect Payment
            </Button>}
          </div>
        </div>

      <div className="grid grid-cols-1 items-start gap-4 lg:grid-cols-[250px_minmax(0,1fr)] xl:grid-cols-[250px_minmax(0,1fr)_280px]">
        <aside className="space-y-4">
          <Card className="rounded-2xl">
            <CardContent className="space-y-5 p-5">
              <div className="flex flex-col items-center text-center">
                <Avatar className="mt-3 h-20 w-20 rounded-full">
                  <AvatarImage src={customer.avatar} alt={customer.name} className="object-cover" />
                  <AvatarFallback className="rounded-full bg-[#AFB7FF] text-xl font-bold text-[#0C0D19]">{getInitials(customer.name)}</AvatarFallback>
                </Avatar>
                <h1 className="mt-3 text-lg font-extrabold text-slate-900 dark:text-white">{customer.name}</h1>
                <span className="mt-1 rounded-md bg-[#F2F3FF] px-2 py-1 font-mono text-xs font-semibold text-[#0C0D19]">{customer.customerId}</span>
                <div className="mt-3 flex flex-wrap justify-center gap-2">
                  <Badge variant={customer.status === "blacklisted" ? "destructive" : "outline"} className={`capitalize ${customer.status === "active" ? "border-transparent bg-[#EBF9BB] text-[#0C0D19]" : customer.status === "inactive" ? "border-transparent bg-[#F3F3F3] text-[#6D6E75]" : ""}`}>{customer.status}</Badge>
                  {customer.customerType && <Badge variant="outline" className="capitalize border-transparent bg-[#F2F3FF] text-[#0C0D19]">{customer.customerType === "group" ? "Group member" : customer.customerType}</Badge>}
                </div>
                {customer.occupation && <p className="mt-3 text-sm text-slate-600 dark:text-slate-300">{customer.occupation}</p>}
              </div>

              <div className="border-t border-slate-100 pt-4 dark:border-slate-800">
                <h2 className="mb-1 text-sm font-bold text-slate-900 dark:text-white">Contact Information</h2>
                <ProfileFact label="Primary phone" value={customer.phone} />
                <ProfileFact label="Alternative phone" value={customer.alternatePhone} />
                <ProfileFact label="Address" value={customer.address} />
              </div>

              {(maskedIdentity || customer.kycStatus) && <div className="border-t border-slate-100 pt-4 dark:border-slate-800">
                <h2 className="mb-1 flex items-center gap-2 text-sm font-bold text-slate-900 dark:text-white"><ShieldCheck className="h-4 w-4 text-[#6D6E75]" />Identity & KYC</h2>
                <ProfileFact label="Identity number" value={maskedIdentity} />
                <ProfileFact label="KYC status" value={customer.kycStatus?.replace(/_/g, " ")} />
              </div>}

              <div className="border-t border-slate-100 pt-4 dark:border-slate-800">
                <h2 className="mb-1 text-sm font-bold text-slate-900 dark:text-white">Assignment</h2>
                <ProfileFact label="Branch" value={branch?.name} />
                <ProfileFact label="Field officer" value={assignedStaff?.name} />
                <ProfileFact label="Registered" value={customer.registeredAt ? formatDateTime(customer.registeredAt) : null} />
              </div>
            </CardContent>
          </Card>
          <Card className="rounded-2xl">
            <CardHeader className="pb-2"><CardTitle className="text-sm font-bold">Guarantor Summary</CardTitle></CardHeader>
            <CardContent>
              <ProfileFact label="Guarantor" value={customer.guarantorName || customer.guarantorPhone || "No guarantor data exposed"} />
              <p className="mt-2 text-xs text-slate-500">Verification status and active guarantee exposure are not available in this profile.</p>
            </CardContent>
          </Card>
        </aside>
        <section className="min-w-0">
      {/* Profile Detail Tabs */}
      <Tabs defaultValue="overview" className="space-y-4">
        <TabsList className="w-full justify-start overflow-x-auto bg-[#F3F3F3] dark:bg-slate-800">
          <TabsTrigger className={profileTabClass} value="overview">Overview</TabsTrigger>
          <TabsTrigger className={profileTabClass} value="financing">Financing</TabsTrigger>
          <TabsTrigger className={profileTabClass} value="savings">Savings</TabsTrigger>
          <TabsTrigger className={profileTabClass} value="guarantors">Guarantors</TabsTrigger>
          <TabsTrigger className={profileTabClass} value="documents">Documents</TabsTrigger>
          <TabsTrigger className={profileTabClass} value="activity">Activity History</TabsTrigger>
        </TabsList>

        {/* TAB 1: OVERVIEW */}
        <TabsContent value="overview" className="space-y-4">
          <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
            {/* Active Loan Progress */}
            {activeLoan ? (
              <Card className="rounded-2xl">
                <CardHeader className="pb-2">
                  <CardTitle className="text-sm font-bold flex items-center gap-2">
                    <CreditCard className="h-4 w-4 text-[#6D6E75]" />
                    Financing Contract · {activeLoan.loanId}
                  </CardTitle>
                </CardHeader>
                <CardContent className="space-y-3 text-xs">
                  <div className="flex justify-between py-1 border-b border-slate-100 dark:border-slate-800">
                    <span className="text-slate-500">Contract amount:</span>
                    <span className="font-semibold financial-value">{formatCurrency(activeLoan.principal)}</span>
                  </div>
                  <div className="flex justify-between py-1 border-b border-slate-100 dark:border-slate-800">
                    <span className="text-slate-500">Recorded contractual amount:</span>
                    <span className="font-bold financial-value text-slate-900 dark:text-white">
                      {formatCurrency(activeLoan.totalPayable)}
                    </span>
                  </div>

                  <div className="space-y-1.5 pt-2">
                    <div className="flex justify-between text-[11px]">
                      <span>Collected: {formatCurrency(activeLoan.totalPaid)}</span>
                      <span className="font-semibold text-[#0C0D19]">
                        {activeLoan.totalPayable > 0 ? Math.round((activeLoan.totalPaid / activeLoan.totalPayable) * 100) : 0}%
                      </span>
                    </div>
                    <div className="h-2 w-full rounded-full bg-slate-100 dark:bg-slate-800 overflow-hidden">
                      <div
                        className="h-full rounded-full bg-[#AFB7FF]"
                        style={{
                          width: `${activeLoan.totalPayable > 0 ? Math.min(100, Math.max(0, (activeLoan.totalPaid / activeLoan.totalPayable) * 100)) : 0}%`,
                        }}
                      />
                    </div>
                  </div>
                </CardContent>
              </Card>
            ) : (
              <Card className="rounded-2xl p-6 text-center text-xs text-slate-400 space-y-3">
                <p>No active financing contract is recorded for this customer.</p>
              </Card>
            )}

            {/* Savings Details */}
            {savings ? (
              <Card className="rounded-2xl">
                <CardHeader className="pb-2 flex flex-row items-center justify-between">
                  <CardTitle className="text-sm font-bold flex items-center gap-2">
                    <PiggyBank className="h-4 w-4 text-[#6D6E75]" />
                    Savings Account Overview
                  </CardTitle>
                  {canManage && <Button
                    size="sm"
                    variant="outline"
                    onClick={() => setIsDepositModalOpen(true)}
                    className="h-7 border-[#D2F55C] text-xs text-[#0C0D19] hover:bg-[#EBF9BB]"
                  >
                    <Plus className="h-3 w-3 mr-1" /> Deposit
                  </Button>}
                </CardHeader>
                <CardContent className="space-y-3 text-xs">
                  <div className="flex justify-between py-1 border-b border-slate-100 dark:border-slate-800">
                    <span className="text-slate-500">Current Balance:</span>
                    <span className="font-bold financial-value text-[#0C0D19] text-sm">
                      {formatCurrency(savings.balance)}
                    </span>
                  </div>
                  <div className="flex justify-between py-1 border-b border-slate-100 dark:border-slate-800">
                    <span className="text-slate-500">Monthly contribution:</span>
                    <span className="font-semibold financial-value">{formatCurrency(savings.monthlyContribution)}</span>
                  </div>
                  <div className="flex justify-between py-1 border-b border-slate-100 dark:border-slate-800">
                    <span className="text-slate-500">Total Lifetime Deposited:</span>
                    <span className="font-semibold financial-value">{formatCurrency(savings.totalDeposited)}</span>
                  </div>
                  <div className="flex justify-between py-1">
                    <span className="text-slate-500">Total Withdrawn:</span>
                    <span className="font-semibold financial-value">{formatCurrency(savings.totalWithdrawn)}</span>
                  </div>
                </CardContent>
              </Card>
            ) : null}
          </div>
        </TabsContent>

        <TabsContent value="financing" className="space-y-4">
          {custLoans.length ? custLoans.map((loan) => (
            <Card key={loan.id} className="rounded-2xl">
              <CardHeader className="pb-3">
                <div className="flex flex-wrap items-start justify-between gap-3">
                  <div>
                    <CardTitle className="text-sm font-bold">Financing Contract · {loan.loanId}</CardTitle>
                    {loan.purpose && <p className="mt-1 text-xs text-slate-500">{loan.purpose}</p>}
                  </div>
                  <Badge variant={loan.status === "overdue" ? "destructive" : "outline"} className={`capitalize ${loan.status === "active" ? "border-transparent bg-[#EBF9BB] text-[#0C0D19]" : loan.status === "overdue" ? "" : "border-transparent bg-[#F3F3F3] text-[#6D6E75]"}`}>{loan.status}</Badge>
                </div>
              </CardHeader>
              <CardContent className="space-y-4">
                <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                  {[
                    { label: "Contract amount", value: formatCurrency(loan.principal), highlight: true },
                    { label: "Recorded contract total", value: formatCurrency(loan.totalPayable), highlight: true },
                    { label: "Outstanding", value: formatCurrency(loan.outstanding), highlight: true },
                    { label: "Frequency", value: loan.frequency },
                    { label: "Start date", value: loan.startDate ? formatDateTime(loan.startDate) : null },
                    { label: "End date", value: loan.endDate ? formatDateTime(loan.endDate) : null },
                  ].filter((metric) => metric.value).map((metric) => (
                    <div
                      key={metric.label}
                      className={`min-h-20 rounded-xl border p-3 ${metric.highlight
                        ? "border-[#AFB7FF]/70 bg-[#F2F3FF]"
                        : "border-slate-100 bg-[#F7F8F6] dark:border-slate-800 dark:bg-slate-900"}`}
                    >
                      <p className="text-[11px] font-medium text-slate-500 dark:text-slate-400">{metric.label}</p>
                      <p className={`mt-2 break-words font-bold financial-value ${metric.highlight
                        ? "text-base text-[#0C0D19]"
                        : "text-sm text-slate-800 dark:text-slate-200"} ${metric.label === "Frequency" ? "capitalize" : ""}`}>
                        {metric.value}
                      </p>
                    </div>
                  ))}
                </div>
                {loan.installments?.length ? <div className="overflow-x-auto rounded-lg border border-slate-100 dark:border-slate-800">
                  <table className="w-full text-xs">
                    <thead className="bg-slate-50 text-left text-[11px] uppercase text-slate-500 dark:bg-slate-900">
                      <tr><th className="px-3 py-2">Schedule</th><th className="px-3 py-2">Due date</th><th className="px-3 py-2">Expected</th><th className="px-3 py-2">Collected</th><th className="px-3 py-2">Status</th></tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                      {loan.installments.map((installment) => <tr key={installment.id}>
                        <td className="px-3 py-2 font-mono">#{installment.installmentNo}</td>
                        <td className="px-3 py-2">{formatDateTime(installment.dueDate)}</td>
                        <td className="px-3 py-2 financial-value">{formatCurrency(installment.expected)}</td>
                        <td className="px-3 py-2 financial-value">{formatCurrency(installment.paid)}</td>
                        <td className="px-3 py-2"><Badge variant={installment.status === "overdue" ? "destructive" : "outline"} className={`capitalize ${installment.status === "paid" ? "border-transparent bg-[#EBF9BB] text-[#0C0D19]" : installment.status === "overdue" ? "" : "border-transparent bg-[#F3F3F3] text-[#6D6E75]"}`}>{installment.status}</Badge></td>
                      </tr>)}
                    </tbody>
                  </table>
                </div> : <p className="text-xs text-slate-500">No schedule rows are available for this contract.</p>}
              </CardContent>
            </Card>
          )) : <Card className="rounded-2xl"><CardContent className="p-8 text-center text-sm text-slate-500">No financing contracts are recorded for this customer.</CardContent></Card>}
        </TabsContent>

        {/* TAB 3: SAVINGS LEDGER */}
        <TabsContent value="savings">
          <Card className="rounded-2xl overflow-hidden">
            <CardHeader className="pb-3">
              <CardTitle className="text-sm font-bold">
                Member Savings Account Ledger
              </CardTitle>
            </CardHeader>
            <CardContent>
              {savings ? savingsTransactions.length ? (
                <div className="overflow-x-auto max-h-96">
                  <table className="w-full text-xs">
                    <thead className="sticky top-0 bg-slate-50 dark:bg-slate-900 border-b border-slate-200 dark:border-slate-800">
                      <tr className="text-slate-400 text-[11px] uppercase tracking-wider text-left">
                        <th className="py-2.5 px-3">Date</th>
                        <th className="py-2.5 px-3">Type</th>
                        <th className="py-2.5 px-3">Amount</th>
                        <th className="py-2.5 px-3">Balance After</th>
                        <th className="py-2.5 px-3">Particulars</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                      {savingsTransactions.map((tx) => (
                        <tr key={tx.id} className="hover:bg-slate-50">
                          <td className="py-2 px-3 text-slate-500">{formatDateTime(tx.date)}</td>
                          <td className="py-2 px-3">
                            <Badge variant={tx.type === "deposit" ? "outline" : "destructive"} className={tx.type === "deposit" ? "border-transparent bg-[#EBF9BB] text-[#0C0D19]" : ""}>
                              {tx.type}
                            </Badge>
                          </td>
                          <td className={`py-2 px-3 font-semibold financial-value ${tx.type === "deposit" ? "text-[#0C0D19]" : "text-rose-700"}`}>
                            {tx.type === "deposit" ? "+" : "-"}{formatCurrency(tx.amount)}
                          </td>
                          <td className="py-2 px-3 font-bold financial-value text-slate-900 dark:text-white">
                            {formatCurrency(tx.balanceAfter)}
                          </td>
                          <td className="py-2 px-3 text-slate-500">{tx.note}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              ) : <p className="p-6 text-center text-xs text-slate-500">No savings transactions are recorded.</p> : <p className="p-6 text-center text-xs text-slate-500">No savings account has been opened for this customer.</p>}
            </CardContent>
          </Card>
        </TabsContent>

        <TabsContent value="guarantors">
          <Card className="rounded-2xl">
            <CardHeader className="pb-3">
              <CardTitle className="text-sm font-bold">Guarantor Information</CardTitle>
            </CardHeader>
            <CardContent>
              {customer.guarantorName || customer.guarantorPhone ? (
                <div className="divide-y divide-slate-100 dark:divide-slate-800">
                  <ProfileFact label="Name" value={customer.guarantorName} />
                  <ProfileFact label="Phone" value={customer.guarantorPhone} />
                  <p className="py-3 text-xs text-slate-500">Verification status, consent, and guarantee exposure are not available in this customer profile.</p>
                </div>
              ) : (
                <p className="p-6 text-center text-xs text-slate-500">No guarantor details are exposed by the current customer profile record.</p>
              )}
            </CardContent>
          </Card>
        </TabsContent>

        <TabsContent value="documents">
          <Card className="rounded-2xl">
            <CardHeader className="pb-3">
              <CardTitle className="flex items-center gap-2 text-sm font-bold"><FileText className="h-4 w-4 text-[#6D6E75]" />Customer Documents</CardTitle>
            </CardHeader>
            <CardContent className="p-8 text-center text-xs text-slate-500">
              Document metadata and authorized viewing links are not exposed by the current customer profile API.
            </CardContent>
          </Card>
        </TabsContent>

        {/* Activity and collection records */}
        <TabsContent value="activity" className="space-y-4">
          <Card className="rounded-2xl">
            <CardHeader className="pb-3">
              <CardTitle className="text-sm font-bold">Customer Activity</CardTitle>
            </CardHeader>
            <CardContent>
              {activity.length ? (
                <ol className="space-y-4">
                  {activity.slice(0, 10).map((item) => (
                    <li key={item.id} className="flex gap-3">
                      <span className="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-[#AFB7FF]" />
                      <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap items-start justify-between gap-2">
                          <p className="text-xs font-semibold text-slate-900 dark:text-white">{item.title}</p>
                          <time className="text-[11px] text-slate-500">{formatDateTime(item.date)}</time>
                        </div>
                        <p className="mt-1 break-words text-xs text-slate-600 dark:text-slate-300">{item.detail}</p>
                        {item.actor && <p className="mt-1 text-[11px] text-slate-500">Recorded by {item.actor}</p>}
                      </div>
                    </li>
                  ))}
                </ol>
              ) : <p className="text-center text-xs text-slate-500">No customer activity records are available.</p>}
            </CardContent>
          </Card>

          <Card className="rounded-2xl overflow-hidden">
            <CardHeader className="pb-3">
              <CardTitle className="text-sm font-bold">Collection Receipts</CardTitle>
            </CardHeader>
            <CardContent>
              <div className="overflow-x-auto">
                <table className="w-full text-xs">
                  <thead>
                    <tr className="border-b border-slate-200 dark:border-slate-800 text-slate-400 text-[11px] uppercase tracking-wider text-left">
                      <th className="py-2.5 px-3">Receipt No</th>
                      <th className="py-2.5 px-3">Financing Collected</th>
                      <th className="py-2.5 px-3">Savings Deposited</th>
                      <th className="py-2.5 px-3">Total Collected</th>
                      <th className="py-2.5 px-3">Date</th>
                      <th className="py-2.5 px-3 text-right">Action</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                    {custCollections.length === 0 ? (
                      <tr>
                        <td colSpan={6} className="py-8 text-center text-xs text-slate-400">
                          No collection receipts recorded for this member yet.
                        </td>
                      </tr>
                    ) : (
                      custCollections.map((c) => (
                        <tr key={c.id} className="hover:bg-slate-50">
                          <td className="py-2.5 px-3 font-mono font-semibold text-[#0C0D19]">
                            {c.receiptNo}
                          </td>
                          <td className="py-2.5 px-3 financial-value">{formatCurrency(c.loanAmount)}</td>
                          <td className="py-2.5 px-3 financial-value text-[#0C0D19]">
                            {formatCurrency(c.savingsAmount)}
                          </td>
                          <td className="py-2.5 px-3 font-bold financial-value text-slate-900 dark:text-white">
                            {formatCurrency(c.totalAmount)}
                          </td>
                          <td className="py-2.5 px-3 text-slate-400">{formatDateTime(c.collectedAt)}</td>
                          <td className="py-2.5 px-3 text-right">
                            <Button
                              size="sm"
                              variant="outline"
                              className="h-7 text-xs"
                              onClick={() => setSelectedReceiptForView(c)}
                            >
                              <Eye className="h-3.5 w-3.5 mr-1" /> View Receipt
                            </Button>
                          </td>
                        </tr>
                      ))
                    )}
                  </tbody>
                </table>
              </div>
            </CardContent>
          </Card>
        </TabsContent>
      </Tabs>
        </section>

        <aside className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-1">
          <Card className="rounded-2xl">
            <CardHeader className="pb-2">
              <CardTitle className="flex items-center gap-2 text-sm font-bold"><ShieldCheck className="h-4 w-4 text-[#6D6E75]" />KYC Status</CardTitle>
            </CardHeader>
            <CardContent className="space-y-3">
              <Badge variant={customer.kycStatus === "rejected" ? "destructive" : "outline"} className={`capitalize ${customer.kycStatus === "verified" ? "border-transparent bg-[#EBF9BB] text-[#0C0D19]" : customer.kycStatus === "rejected" ? "" : "border-transparent bg-[#F2F3FF] text-[#0C0D19]"}`}>
                {customer.kycStatus?.replace(/_/g, " ") || "Not recorded"}
              </Badge>
              <p className="text-xs text-slate-500">Only the overall KYC status is available on this customer record.</p>
            </CardContent>
          </Card>

          <Card className="rounded-2xl">
            <CardHeader className="pb-2"><CardTitle className="text-sm font-bold">Financial Summary</CardTitle></CardHeader>
            <CardContent className="divide-y divide-slate-100 dark:divide-slate-800">
              <ProfileFact label="Total financing" value={financedContracts.length ? formatCurrency(totalFinanced) : "—"} />
              <ProfileFact label="Outstanding" value={openFinancing.length ? formatCurrency(financingOutstanding) : "—"} />
              <ProfileFact label="Financing collected" value={custCollections.length ? formatCurrency(financingCollected) : "—"} />
              <ProfileFact label="Total collected" value={custCollections.length ? formatCurrency(totalCollected) : "—"} />
              <ProfileFact label="Savings balance" value={savings ? formatCurrency(savings.balance) : "—"} />
              <ProfileFact label="Open contracts" value={String(openFinancing.length)} />
            </CardContent>
          </Card>

          <Card className="rounded-2xl">
            <CardHeader className="pb-2"><CardTitle className="flex items-center gap-2 text-sm font-bold"><Calendar className="h-4 w-4 text-[#6D6E75]" />Upcoming Obligations</CardTitle></CardHeader>
            <CardContent>
              {upcomingObligations.length ? (
                <div className="space-y-3">
                  {upcomingObligations.map(({ loan, installment }) => {
                    const remaining = Number(installment.outstanding ?? Math.max(Number(installment.expected) - Number(installment.paid), 0));
                    return <div key={`${loan.id}-${installment.id}`} className="flex items-start justify-between gap-3 border-b border-slate-100 pb-2 last:border-0 dark:border-slate-800">
                      <div className="min-w-0">
                        <p className="text-xs font-semibold text-slate-900 dark:text-white">{loan.loanId}</p>
                        <p className="text-[11px] text-slate-500">{formatDateTime(installment.dueDate)}</p>
                      </div>
                      <div className="shrink-0 text-right">
                        <p className="text-xs font-bold financial-value">{formatCurrency(remaining)}</p>
                        <Badge variant={installment.status === "overdue" ? "destructive" : "secondary"} className="mt-1 capitalize">{installment.status}</Badge>
                      </div>
                    </div>;
                  })}
                </div>
              ) : <p className="text-xs text-slate-500">No scheduled obligations are available.</p>}
            </CardContent>
          </Card>

          <Card className="rounded-2xl">
            <CardHeader className="pb-2"><CardTitle className="text-sm font-bold">Branch & Field Officer</CardTitle></CardHeader>
            <CardContent className="divide-y divide-slate-100 dark:divide-slate-800">
              <ProfileFact label="Branch" value={branch?.name || "Not assigned"} />
              <ProfileFact label="Field officer" value={assignedStaff?.name || "Not assigned"} />
              <ProfileFact label="Customer status" value={customer.status} />
            </CardContent>
          </Card>
        </aside>
      </div>

      {/* Collection Modal for this customer */}
      <CombinedCollectionModal
        isOpen={isCollectModalOpen}
        onClose={() => setIsCollectModalOpen(false)}
        preselectedCustomerId={customer.id}
      />

      {selectedReceiptForView && (
        <Dialog open onOpenChange={(open) => !open && setSelectedReceiptForView(null)}>
          <DialogContent className="max-w-lg">
            <DialogHeader><DialogTitle>Payment Receipt</DialogTitle></DialogHeader>
            <ReceiptView
              collection={selectedReceiptForView}
              customer={customer}
              loan={custLoans.find((loan) => String(loan.id) === String(selectedReceiptForView.loanId))}
              savingsAccount={savings}
              onClose={() => setSelectedReceiptForView(null)}
              isHistorical
            />
          </DialogContent>
        </Dialog>
      )}

      {/* Direct Deposit Modal */}
      <Dialog open={isDepositModalOpen} onOpenChange={setIsDepositModalOpen}>
        <DialogContent className="max-w-md">
          <DialogHeader>
            <DialogTitle>Customer Savings Deposit</DialogTitle>
          </DialogHeader>

          <form onSubmit={handleDepositSubmit} className="space-y-3.5 pt-2 text-xs">
            <div>
              <label className="font-semibold text-slate-700 dark:text-slate-300">
                Deposit Amount *
              </label>
              <Input
                type="number"
                min="50"
                step="50"
                value={depositAmount}
                onChange={(e) => setDepositAmount(Number(e.target.value))}
                className="font-bold financial-value mt-1 text-[#0C0D19]"
                required
              />
            </div>

            <div>
              <label className="font-semibold text-slate-700 dark:text-slate-300">
                Deposit Note
              </label>
              <Input
                value={depositNote}
                onChange={(e) => setDepositNote(e.target.value)}
                className="mt-1"
              />
            </div>

            <div className="flex justify-end gap-2 pt-3 border-t border-slate-100 dark:border-slate-800">
              <Button type="button" variant="outline" onClick={() => setIsDepositModalOpen(false)}>
                Cancel
              </Button>
              <Button type="submit" variant="default" className="bg-[#D2F55C] text-[#0C0D19] hover:bg-[#C6E643] focus-visible:ring-[#AFB7FF]">
                Confirm Deposit {formatCurrency(depositAmount)}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      {/* Edit Customer Profile Modal */}
      <Dialog open={isEditModalOpen} onOpenChange={setIsEditModalOpen}>
        <DialogContent className="max-w-md rounded-3xl">
          <DialogHeader>
            <DialogTitle className="flex items-center gap-2 text-[#0C0D19] dark:text-slate-100">
              <Edit2 className="h-5 w-5" />
              <span>Edit Member Profile</span>
            </DialogTitle>
          </DialogHeader>

          <form onSubmit={handleEditSubmit} className="space-y-3.5 pt-2 text-xs">
            <div>
              <label className="font-semibold text-slate-700 dark:text-slate-300">
                Full Name (English) *
              </label>
              <Input
                value={editFormData.name}
                onChange={(e) => setEditFormData({ ...editFormData, name: e.target.value })}
                required
              />
            </div>


            <div className="grid grid-cols-2 gap-3">
              <div>
                <label className="font-semibold text-slate-700 dark:text-slate-300">
                  Mobile Phone *
                </label>
                <Input
                  value={editFormData.phone}
                  onChange={(e) => setEditFormData({ ...editFormData, phone: e.target.value })}
                  required
                />
              </div>

              <div>
                <label className="font-semibold text-slate-700 dark:text-slate-300">
                  Identity Number
                </label>
                <Input
                  value={editFormData.nid}
                  onChange={(e) => setEditFormData({ ...editFormData, nid: e.target.value })}
                  className="font-mono"
                />
              </div>
            </div>

            <div>
              <label className="font-semibold text-slate-700 dark:text-slate-300">
                Residential Address *
              </label>
              <Input
                value={editFormData.address}
                onChange={(e) => setEditFormData({ ...editFormData, address: e.target.value })}
                required
              />
            </div>

            <div className="grid grid-cols-2 gap-3">
              <div>
                <label className="font-semibold text-slate-700 dark:text-slate-300">
                  Occupation
                </label>
                <Input
                  value={editFormData.occupation}
                  onChange={(e) => setEditFormData({ ...editFormData, occupation: e.target.value })}
                />
              </div>

              <div>
                <label className="font-semibold text-slate-700 dark:text-slate-300">
                  Branch
                </label>
                <select
                  value={editFormData.branchId}
                  onChange={(e) => setEditFormData({ ...editFormData, branchId: e.target.value })}
                  className="flex h-10 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-medium dark:border-slate-800 dark:bg-slate-900 mt-1"
                >
                  {branches.map((b) => (
                    <option key={b.id} value={b.id}>
                      {b.name}
                    </option>
                  ))}
                </select>
              </div>
            </div>

            <div className="grid grid-cols-2 gap-3">
              <div>
                <label className="font-semibold text-slate-700 dark:text-slate-300">
                  Guarantor Name
                </label>
                <Input
                  value={editFormData.guarantorName}
                  onChange={(e) => setEditFormData({ ...editFormData, guarantorName: e.target.value })}
                  placeholder="e.g. Abdul Karim"
                />
              </div>

              <div>
                <label className="font-semibold text-slate-700 dark:text-slate-300">
                  Guarantor Phone
                </label>
                <Input
                  value={editFormData.guarantorPhone}
                  onChange={(e) => setEditFormData({ ...editFormData, guarantorPhone: e.target.value })}
                  placeholder="+252612345678"
                />
              </div>
            </div>

            <div className="flex justify-end gap-2 pt-3 border-t border-slate-100 dark:border-slate-800">
              <Button type="button" variant="outline" onClick={() => setIsEditModalOpen(false)}>
                Cancel
              </Button>
              <Button type="submit" variant="default" className="bg-[#D2F55C] text-[#0C0D19] hover:bg-[#C6E643] focus-visible:ring-[#AFB7FF] font-semibold">
                Save Member Details
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
    </ErrorBoundary>
  );
};
