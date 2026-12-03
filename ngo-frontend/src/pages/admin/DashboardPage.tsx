import React, { useState, useEffect } from "react";
import { HugeiconsIcon } from "@hugeicons/react";
import {
  BinaryCodeIcon,
  ChartLineIcon,
  ChevronDownIcon,
  ChevronLeftIcon,
  ChevronRightIcon,
  MoreHorizontalIcon,
  PencilEdit01Icon,
  UserIcon,
  UsersIcon,
} from "@hugeicons/core-free-icons";
import {
  useCustomerStore,
  useLoanStore,
  useSavingsStore,
  useCollectionStore,
  useBranchStore,
  useDueItems,
} from "@/store";
import { formatCurrency, formatTime, getInitials } from "@/lib/utils";
import { StatCard } from "@/components/ui/stat-card";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { toast } from "@/components/ui/toast-system";
import { CardSkeleton, TableSkeleton } from "@/components/ui/loading-state";
import { ErrorBoundary } from "@/components/ui/error-state";
import {
  HandCoins,
  FileText,
  Users,
  Building2,
  CalendarCheck,
  ArrowUpRight,
  Receipt,
  Eye,
  Calendar,
  Layers,
  Sparkles,
  Bell,
  CheckCircle,
  Plus,
} from "@/lib/icons";
import {
  ResponsiveContainer,
  Bar,
  ComposedChart,
  Line,
  XAxis,
  YAxis,
  Tooltip,
  CartesianGrid,
} from "recharts";
import { CombinedCollectionModal } from "@/components/collection/CombinedCollectionModal";
import { useNavigate } from "react-router-dom";
import { api } from "@/lib/api";

type ApplicantStatusFilter = "All" | "In-Review" | "Interview" | "Hired";

const vacancies = [
  {
    title: "Software Developer",
    type: "Full-time",
    location: "Remote",
    applicants: 120,
    salary: "$70K - $90K",
    salaryNote: "per year",
    icon: BinaryCodeIcon,
    iconColor: "bg-brand-200",
  },
  {
    title: "Graphic Designer",
    type: "Part-time",
    location: "Hybrid",
    applicants: 75,
    salary: "$40K - $55K",
    salaryNote: "per year (pro-rated)",
    icon: PencilEdit01Icon,
    iconColor: "bg-accent-300",
  },
  {
    title: "Sales Manager",
    type: "Full-time",
    location: "On-site",
    applicants: 75,
    salary: "$65K - $80K",
    salaryNote: "per year + commission",
    icon: ChartLineIcon,
    iconColor: "bg-brand-200",
  },
  {
    title: "HR Coordinator",
    type: "Contract",
    location: "Remote",
    applicants: 60,
    salary: "$50K - $60K",
    salaryNote: "per year",
    icon: UserIcon,
    iconColor: "bg-accent-300",
  },
];

const applicationTrend = [
  { month: "Jun", applications: 118, trend: 250 },
  { month: "Jul", applications: 145, trend: 315 },
  { month: "Aug", applications: 205, trend: 155 },
  { month: "Sep", applications: 152, trend: 315 },
  { month: "Oct", applications: 112, trend: 70 },
  { month: "Nov", applications: 222, trend: 220 },
  { month: "Dec", applications: 298, trend: 390 },
];

const departmentApplications = [
  { name: "Engineering", percent: 30, applications: 158, color: "bg-brand-300" },
  { name: "Sales", percent: 25, applications: 131, color: "bg-accent-300" },
  { name: "Marketing", percent: 20, applications: 105, color: "bg-brand-200" },
  { name: "Human Resources", percent: 25, applications: 131, color: "bg-brand-300" },
];

const employmentTypes = [
  { name: "Full Time", percent: 50, people: 263, color: "bg-accent-300" },
  { name: "Contract", percent: 25, people: 131, color: "bg-brand-300" },
  { name: "Part Time", percent: 20, people: 105, color: "bg-brand-200" },
  { name: "Intern", percent: 5, people: 26, color: "bg-slate-200" },
];

const scheduleDays = [
  { weekday: "Sat", date: 9 },
  { weekday: "Sun", date: 10 },
  { weekday: "Mon", date: 11 },
  { weekday: "Tue", date: 12, active: true },
  { weekday: "Wed", date: 13, muted: true },
  { weekday: "Thu", date: 14, muted: true },
  { weekday: "Fri", date: 15, muted: true },
];

const scheduleEvents = [
  { time: "10:00 AM", title: "Product Training Session", team: "Customer Support", color: "bg-brand-50" },
  { time: "11:30 AM", title: "Budget Review Meeting", team: "Finance", color: "bg-accent-100" },
  { time: "2:00 PM", title: "Website Redesign Update", team: "Marketing", color: "bg-brand-50" },
  { time: "3:30 PM", title: "Compliance Training", team: "Human Resources", color: "bg-accent-100" },
];

const applicantRecords = [
  { name: "Alex Boide", email: "a.boide@hirezy.com", role: "Software Engineer", date: "2030-04-15", employment: "Full-time", status: "Interview", score: 70 },
  { name: "Sandra Maxine", email: "s.maxine@hirezy.com", role: "Marketing Manager", date: "2030-04-20", employment: "Part-time", status: "Hired", score: 90 },
  { name: "Bob Lee", email: "b.lee@hirezy.com", role: "Sales Associate", date: "2030-04-18", employment: "Temporary", status: "In-Review", score: 30 },
  { name: "Alice Johnson", email: "a.johnson@hirezy.com", role: "HR Specialist", date: "2030-04-10", employment: "Contract", status: "Interview", score: 80 },
  { name: "Mark Brown", email: "m.brown@hirezy.com", role: "Financial Analyst", date: "2030-04-22", employment: "Full-time", status: "Hired", score: 100 },
];

const activityGroups = [
  {
    label: "Today",
    events: [
      { time: "10:15 AM", text: "Darren Wright viewed 15 candidate profiles for the Software Developer position", icon: Eye, color: "bg-accent-300" },
      { time: "9:50 AM", text: "Caren Smith scheduled interviews with 3 candidates for the Marketing Manager role", icon: Calendar, color: "bg-brand-200" },
      { time: "9:30 AM", text: "Automated reminder sent to Bob Lee to complete interview feedback", icon: Bell, color: "bg-accent-300" },
    ],
  },
  {
    label: "Yesterday",
    events: [
      { time: "4:45 PM", text: "New job posting for a Project Manager created by Alice Johnson", icon: Plus, color: "bg-brand-200" },
      { time: "3:30 PM", text: "Offer letter accepted by candidate Mark Brown for the Financial Analyst position", icon: CheckCircle, color: "bg-accent-300" },
    ],
  },
];

export const DashboardPage: React.FC = () => {
  const navigate = useNavigate();
  const { customers } = useCustomerStore();
  const { loans } = useLoanStore();
  const { accounts } = useSavingsStore();
  const { collections } = useCollectionStore();
  const { branches, selectedBranchId } = useBranchStore();

  const dueItems = useDueItems(selectedBranchId);
  const [applicantFilter, setApplicantFilter] = useState<ApplicantStatusFilter>("All");
  const visibleApplicants = applicantRecords.filter(
    (applicant) => applicantFilter === "All" || applicant.status === applicantFilter
  );

  const [selectedCustomerIdForCollect, setSelectedCustomerIdForCollect] = useState<string | null>(null);
  const [isCollectModalOpen, setIsCollectModalOpen] = useState(false);
  const [isLoading, setIsLoading] = useState(true);
  const [opsSummary, setOpsSummary] = useState<{ disbursedAmount: string; disbursedMonth: number; pendingVerification: number } | null>(null);
  const [scheduleSummary, setScheduleSummary] = useState<{ dueToday: number; outstanding: number; paid: number; total: number } | null>(null);

  useEffect(() => {
    let cancelled = false;
    const branch = selectedBranchId ? String(selectedBranchId) : undefined;
    api.disbursements.summary(branch).then((r) => {
      if (!cancelled && r?.data) {
        setOpsSummary({
          disbursedAmount: String(r.data.totalDisbursedAmount ?? "0"),
          disbursedMonth: Number(r.data.disbursedThisMonth ?? 0),
          pendingVerification: Number(r.data.pendingVerification ?? 0),
        });
      }
    }).catch(() => {});
    api.schedules.summary(branch).then((r) => {
      if (!cancelled && r?.data) {
        setScheduleSummary({
          dueToday: Number(r.data.dueToday ?? 0),
          outstanding: Number(r.data.outstanding ?? 0),
          paid: Number(r.data.paid ?? 0),
          total: Number(r.data.totalInstallments ?? 0),
        });
      }
    }).catch(() => {});
    return () => { cancelled = true; };
  }, [selectedBranchId]);

  useEffect(() => {
    // Simulate data hydration transition (immediate for seeded data)
    const t = setTimeout(() => setIsLoading(false), 600);
    return () => clearTimeout(t);
  }, []);

  // Compute live financial totals
  const totalOutstanding = loans
    .filter((l) => l.status === "active" || l.status === "overdue")
    .reduce((sum, l) => sum + Number(l.outstanding || 0), 0);

  const totalSavings = accounts.reduce((sum, a) => sum + Number(a.balance || 0), 0);

  const branchCollections = selectedBranchId
    ? collections.filter((c) => String(c.branchId) === String(selectedBranchId))
    : collections;

  const todayCollections = branchCollections.slice(0, 8);
  const todayLoanTotal = branchCollections.reduce((sum, c) => sum + Number(c.loanAmount || 0), 0);
  const todaySavingsTotal = branchCollections.reduce((sum, c) => sum + Number(c.savingsAmount || 0), 0);
  const todayTotal = todayLoanTotal + todaySavingsTotal;

  const activeLoansCount = loans.filter((l) => l.status === "active").length;
  const activeCustomersCount = customers.filter((c) => c.status === "active").length;

  const handleCollectCustomer = (customerId: string) => {
    setSelectedCustomerIdForCollect(customerId);
    setIsCollectModalOpen(true);
  };

  if (isLoading) {
    return (
      <div className="space-y-6 pb-16">
        <div className="flex items-center justify-between">
          <div className="space-y-1.5">
            <div className="h-8 w-80 animate-pulse rounded-xl bg-slate-200 dark:bg-slate-800" />
            <div className="h-4 w-96 animate-pulse rounded-lg bg-slate-100 dark:bg-slate-800/60" />
          </div>
          <div className="h-10 w-36 animate-pulse rounded-xl bg-slate-200 dark:bg-slate-800" />
        </div>
        <CardSkeleton count={4} />
        <TableSkeleton rows={5} cols={5} />
      </div>
    );
  }

  return (
    <ErrorBoundary fallbackTitle="Dashboard Render Error">
    <div className="space-y-6 animate-fade-in pb-16">
      {/* Header Banner */}
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <div className="flex items-center gap-2">
            <h1 className="text-2xl sm:text-3xl font-extrabold tracking-tight text-slate-900 dark:text-white">
              Easy MFI Dashboard
            </h1>
            <Badge variant="default" className="text-xs">Live System</Badge>
          </div>
          <p className="text-xs sm:text-sm text-slate-500 dark:text-slate-400 mt-1">
            Real-time dual-account credit portfolio, member savings vault, and multi-branch collection trends.
          </p>
        </div>

        <div className="flex items-center gap-2.5">
          <Button
            variant="default"
            size="default"
            className="gap-2 shadow-xs font-semibold bg-brand-700 hover:bg-brand-800 text-white"
            onClick={() => {
              setSelectedCustomerIdForCollect(null);
              setIsCollectModalOpen(true);
            }}
          >
            <HandCoins className="h-4 w-4 text-brand-200" />
            + New Collection
          </Button>

          <Button
            variant="outline"
            size="default"
            className="gap-2"
            onClick={() => navigate("/admin/reports")}
          >
            <FileText className="h-4 w-4" />
            View Reports
          </Button>
        </div>
      </div>

      {/* Primary KPI Grid */}
      <div className="flex flex-wrap gap-4">
        <StatCard
          title="Today's Combined Collection"
          value={formatCurrency(todayTotal)}
          trend={{ value: "+14.2% vs yesterday" }}
          subtitle={`Loan: ${formatCurrency(todayLoanTotal)} • Savings: ${formatCurrency(todaySavingsTotal)}`}
        />

        <StatCard
          title="Active Loan Portfolio"
          value={formatCurrency(totalOutstanding)}
          subtitle={`${activeLoansCount} Running Weekly Cycles`}
        />

        <StatCard
          title="Member Savings Vault"
          value={formatCurrency(totalSavings)}
          trend={{ value: "+$18,500 this week" }}
          subtitle="Total member deposits in vault"
        />

        <StatCard
          title="Collection Efficiency"
          value="96.4%"
          trend={{ value: "Target: 95.0%" }}
          subtitle="Dual account recovery rate"
        />

        <StatCard
          title="Disbursements"
          value={opsSummary ? formatCurrency(Number(opsSummary.disbursedAmount)) : "—"}
          subtitle={opsSummary ? `${opsSummary.disbursedMonth} this month • ${opsSummary.pendingVerification} pending verification` : "Loading…"}
        />

        <StatCard
          title="Today's Due Installments"
          value={scheduleSummary ? String(scheduleSummary.dueToday) : "—"}
          subtitle={scheduleSummary ? `${scheduleSummary.outstanding} outstanding • ${scheduleSummary.paid}/${scheduleSummary.total} paid` : "Loading…"}
        />
      </div>

      {/* Vacancies and application insights */}
      <div className="grid w-full grid-cols-1 items-start gap-5 xl:grid-cols-3">
      <section className="w-full space-y-5">
        <div className="flex items-center justify-between">
          <div className="flex items-baseline gap-1">
            <h2 className="text-base font-semibold leading-5 text-slate-900 dark:text-white">
              Current Vacancies
            </h2>
            <span className="text-xs leading-4 text-slate-500 dark:text-slate-400">
              (104)
            </span>
          </div>
          <button
            type="button"
            onClick={() => toast.info("Vacancy listings are not connected yet.")}
            className="rounded-md bg-white px-2 py-1.5 text-xs font-semibold text-slate-600 shadow-sm hover:bg-slate-50 dark:bg-slate-900 dark:text-slate-300 dark:hover:bg-slate-800"
          >
            See All
          </button>
        </div>

        <div className="space-y-4">
          {vacancies.map((vacancy) => (
            <article
              key={vacancy.title}
              className="rounded-xl bg-[#F7F8F6] p-4 dark:bg-slate-800/60"
            >
              <div className="flex items-start gap-3">
                <div
                  className={`flex h-11 w-11 shrink-0 items-center justify-center rounded-full ${vacancy.iconColor}`}
                >
                  <HugeiconsIcon icon={vacancy.icon} size={22} />
                </div>
                <div className="min-w-0 flex-1">
                  <h3 className="truncate text-base leading-[21px] text-slate-900 dark:text-white">
                    {vacancy.title}
                  </h3>
                  <p className="mt-1 text-xs leading-[17px] text-slate-500 dark:text-slate-400">
                    {vacancy.type}
                    <span className="mx-2 text-slate-300">•</span>
                    {vacancy.location}
                  </p>
                </div>
                <span
                  aria-hidden="true"
                  className="rounded-md bg-slate-100 p-1.5 text-slate-500 dark:bg-slate-700 dark:text-slate-300"
                >
                  <HugeiconsIcon icon={MoreHorizontalIcon} size={16} />
                </span>
              </div>

              <div className="mt-3 flex items-end justify-between gap-3">
                <div className="flex items-center gap-2 text-xs text-slate-600 dark:text-slate-300">
                  <span className="rounded bg-brand-50 p-1 text-slate-500 dark:bg-slate-700 dark:text-slate-300">
                    <HugeiconsIcon icon={UsersIcon} size={16} />
                  </span>
                  <span>
                    <strong className="font-bold text-slate-900 dark:text-white">
                      {vacancy.applicants}
                    </strong>{" "}
                    Applicants
                  </span>
                </div>
                <div className="text-right">
                  <div className="text-sm font-semibold leading-5 text-slate-900 dark:text-white">
                    {vacancy.salary}
                  </div>
                  <div className="text-[10px] leading-[14px] text-slate-500 dark:text-slate-400">
                    {vacancy.salaryNote}
                  </div>
                </div>
              </div>
            </article>
          ))}
        </div>
      </section>

      <div className="w-full min-w-0 space-y-4">
        <Card className="h-[270px] rounded-xl border-0 bg-[#F7F8F6] p-4 shadow-none dark:bg-slate-800/60">
          <div className="flex items-center justify-between">
            <h2 className="text-base font-semibold leading-5 text-slate-900 dark:text-white">
              Applications
            </h2>
            <span className="inline-flex items-center gap-1 rounded-md bg-slate-100 px-2 py-1.5 text-xs font-semibold text-slate-600 dark:bg-slate-700 dark:text-slate-300">
              Last 7 Months
              <HugeiconsIcon icon={ChevronDownIcon} size={14} />
            </span>
          </div>
          <div className="mt-3 h-[205px] w-full">
            <ResponsiveContainer width="100%" height="100%">
              <ComposedChart
                data={applicationTrend}
                margin={{ top: 8, right: 4, left: -18, bottom: 0 }}
              >
                <CartesianGrid
                  strokeDasharray="3 3"
                  vertical={false}
                  stroke="#E7E7E8"
                />
                <XAxis
                  dataKey="month"
                  axisLine={false}
                  tickLine={false}
                  tick={{ fontSize: 10, fill: "#B1B2B5" }}
                />
                <YAxis
                  domain={[0, 400]}
                  ticks={[0, 100, 200, 300, 400]}
                  axisLine={false}
                  tickLine={false}
                  tick={{ fontSize: 10, fill: "#B1B2B5" }}
                />
                <Tooltip
                  formatter={(value) => [`${value}`, "Applications"]}
                  contentStyle={{
                    border: "1px solid #E7E7E8",
                    borderRadius: 6,
                    fontSize: 11,
                  }}
                />
                <Bar
                  dataKey="applications"
                  fill="#AFB7FF"
                  radius={[5, 5, 0, 0]}
                  barSize={22}
                />
                <Line
                  type="monotone"
                  dataKey="trend"
                  stroke="#D2F55C"
                  strokeWidth={2}
                  dot={{ r: 3, fill: "#D2F55C", stroke: "#FDFDFD", strokeWidth: 2 }}
                  activeDot={{ r: 4 }}
                />
              </ComposedChart>
            </ResponsiveContainer>
          </div>
        </Card>

        <Card className="rounded-xl border-0 bg-[#F7F8F6] p-4 shadow-none dark:bg-slate-800/60">
          <div className="flex items-center justify-between gap-2">
            <h2 className="text-base font-semibold leading-5 text-slate-900 dark:text-white">
              Applications by Departments
            </h2>
            <span className="shrink-0 rounded-md bg-slate-100 px-2 py-1.5 text-xs font-semibold text-slate-600 dark:bg-slate-700 dark:text-slate-300">
              Today
            </span>
          </div>
          <div className="mt-5 space-y-4">
            {departmentApplications.map((department) => (
              <div key={department.name} className="space-y-1.5">
                <div className="h-4 overflow-hidden rounded bg-brand-50 dark:bg-slate-700">
                  <div
                    className={`h-full rounded ${department.color}`}
                    style={{ width: `${department.percent}%` }}
                  />
                </div>
                <div className="flex items-baseline justify-between gap-2 text-xs">
                  <span className="text-slate-600 dark:text-slate-300">
                    {department.name}{" "}
                    <span className="text-slate-400">({department.percent}%)</span>
                  </span>
                  <span className="shrink-0 font-semibold text-slate-900 dark:text-white">
                    {department.applications}{" "}
                    <span className="font-normal text-slate-500 dark:text-slate-400">
                      applications
                    </span>
                  </span>
                </div>
              </div>
            ))}
          </div>
        </Card>

      </div>

      <div className="w-full min-w-0 space-y-4">
        <Card className="rounded-xl border-0 bg-[#F7F8F6] p-4 shadow-none dark:bg-slate-800/60">
          <div className="flex items-center justify-between">
            <h2 className="text-base font-semibold leading-5 text-slate-900 dark:text-white">
              Employment Type
            </h2>
            <HugeiconsIcon
              icon={MoreHorizontalIcon}
              size={22}
              className="text-slate-500"
            />
          </div>
          <div className="mt-4">
            <div className="flex items-baseline gap-2">
              <span className="text-xl font-semibold text-slate-900 dark:text-white">
                526
              </span>
              <span className="text-xs text-slate-500 dark:text-slate-400">
                Total Employer &amp; Staff
              </span>
            </div>
            <div
              className="mt-4 flex h-7 gap-[3px]"
              role="img"
              aria-label="Employment types: full time 50%, contract 25%, part time 20%, intern 5%"
            >
              {employmentTypes.map((type) => (
                <div
                  key={type.name}
                  className={`h-full rounded-sm ${type.color}`}
                  style={{ width: `${type.percent}%` }}
                />
              ))}
            </div>
            <div className="mt-5 grid grid-cols-2 gap-x-4 gap-y-3">
              {employmentTypes.map((type) => (
                <div key={type.name} className="flex items-start gap-2">
                  <span className={`mt-1 h-2 w-2 shrink-0 rounded-sm ${type.color}`} />
                  <div className="min-w-0">
                    <div className="flex flex-wrap items-baseline gap-1 text-sm font-medium text-slate-900 dark:text-white">
                      {type.name}
                      <span className="text-xs font-normal text-slate-500 dark:text-slate-400">
                        ({type.percent}%)
                      </span>
                    </div>
                    <div className="text-xs text-slate-500 dark:text-slate-400">
                      {type.people} people
                    </div>
                  </div>
                </div>
              ))}
            </div>
          </div>
        </Card>

        <Card className="rounded-xl border-0 bg-[#F7F8F6] p-4 shadow-none dark:bg-slate-800/60">
          <div className="flex items-center justify-between">
            <h2 className="text-base font-semibold leading-5 text-slate-900 dark:text-white">
              Schedule
            </h2>
            <HugeiconsIcon
              icon={MoreHorizontalIcon}
              size={22}
              className="text-slate-500"
            />
          </div>

          <div className="mt-3 rounded-lg bg-brand-200 px-3 py-3 dark:bg-slate-700">
            <div className="mb-4 flex items-center justify-between">
              <h3 className="text-xl font-bold leading-6 text-slate-900 dark:text-white">
                April <span className="text-slate-600 dark:text-slate-300">2028</span>
              </h3>
              <div className="flex items-center gap-1">
                <span className="rounded-md p-1.5 text-slate-700 dark:text-slate-200">
                  <HugeiconsIcon icon={ChevronLeftIcon} size={20} />
                </span>
                <span className="rounded-md p-1.5 text-slate-700 dark:text-slate-200">
                  <HugeiconsIcon icon={ChevronRightIcon} size={20} />
                </span>
              </div>
            </div>

            <div className="grid grid-cols-7 gap-1">
              {scheduleDays.map((day) => (
                <div
                  key={day.weekday}
                  className={`flex flex-col items-center gap-1 rounded-lg p-1 ${
                    day.active ? "bg-white dark:bg-slate-900" : ""
                  }`}
                >
                  <span className="text-xs text-slate-600 dark:text-slate-300">
                    {day.weekday}
                  </span>
                  <span
                    className={`flex h-8 w-8 items-center justify-center rounded-lg text-base font-medium ${
                      day.active
                        ? "bg-accent-300 text-slate-900"
                        : day.muted
                          ? "text-slate-400"
                          : "text-slate-900 dark:text-white"
                    }`}
                  >
                    {day.date}
                  </span>
                </div>
              ))}
            </div>
          </div>

          <div className="mt-4 space-y-2">
            {scheduleEvents.map((event, index) => (
              <div
                key={event.time}
                className="grid grid-cols-[54px_12px_minmax(0,1fr)] gap-2"
              >
                <span className="pt-1 text-right text-[11px] text-slate-400">
                  {event.time}
                </span>
                <div className="flex flex-col items-center">
                  <span className="mt-1 h-3 w-3 rounded-full border-2 border-brand-300 bg-white dark:bg-slate-900" />
                  {index < scheduleEvents.length - 1 && (
                    <span className="mt-1 h-9 border-l border-dashed border-slate-300 dark:border-slate-600" />
                  )}
                </div>
                <div className={`rounded-lg ${event.color} px-2 py-1.5 dark:bg-slate-700`}>
                  <div className="text-xs font-medium leading-4 text-slate-900 dark:text-white">
                    {event.title}
                  </div>
                  <div className="text-[11px] leading-4 text-slate-500 dark:text-slate-300">
                    {event.team}
                  </div>
                </div>
              </div>
            ))}
          </div>
        </Card>
      </div>
      </div>

      {/* Applicants and recent activity */}
      <div className="grid w-full grid-cols-1 gap-5 xl:grid-cols-[minmax(0,2fr)_minmax(300px,1fr)]">
        <Card className="min-w-0 rounded-xl border-0 bg-[#F7F8F6] p-4 shadow-none dark:bg-slate-800/60">
          <div className="flex flex-col gap-3 pb-4 sm:flex-row sm:items-center sm:justify-between">
            <h2 className="shrink-0 text-base font-semibold leading-5 text-slate-900 dark:text-white">
              Applicants <span className="text-xs font-normal text-slate-500">(1,242)</span>
            </h2>
            <div className="flex min-w-0 items-center gap-2 overflow-x-auto">
              <div className="flex shrink-0 items-center gap-0.5 rounded-lg bg-slate-100 p-0.5 dark:bg-slate-700">
                {(["All", "In-Review", "Interview", "Hired"] as ApplicantStatusFilter[]).map(
                  (status) => (
                    <button
                      key={status}
                      type="button"
                      aria-pressed={applicantFilter === status}
                      onClick={() => setApplicantFilter(status)}
                      className={`rounded-md px-3 py-1.5 text-xs font-semibold transition-colors ${
                        applicantFilter === status
                          ? "bg-accent-300 text-slate-900"
                          : "text-slate-600 hover:bg-white dark:text-slate-300 dark:hover:bg-slate-600"
                      }`}
                    >
                      {status}
                    </button>
                  )
                )}
              </div>
              <button
                type="button"
                onClick={() => toast.info("The full applicant list is not connected yet.")}
                className="shrink-0 rounded-md bg-slate-100 px-2 py-1.5 text-xs font-semibold text-slate-600 dark:bg-slate-700 dark:text-slate-300"
              >
                See All
              </button>
            </div>
          </div>

          <div className="overflow-x-auto">
            <table className="w-full min-w-[720px] border-separate border-spacing-0 text-left">
              <thead>
                <tr className="bg-slate-100 text-[10px] font-medium text-slate-500 dark:bg-slate-700 dark:text-slate-300">
                  {["Name", "Applied Role", "Applied Date", "Employment Type", "Status", "Score"].map(
                    (heading) => (
                      <th key={heading} className="px-3 py-2.5 font-medium first:rounded-l-md last:rounded-r-md">
                        {heading}
                      </th>
                    )
                  )}
                </tr>
              </thead>
              <tbody>
                {visibleApplicants.map((applicant) => (
                  <tr
                    key={applicant.email}
                    className="border-b border-slate-200 bg-white text-xs last:[&>td]:border-0 dark:bg-slate-900"
                  >
                    <td className="border-b border-slate-100 px-3 py-3 dark:border-slate-800">
                      <div className="font-medium text-slate-900 dark:text-white">
                        {applicant.name}
                      </div>
                      <div className="mt-0.5 text-[11px] text-slate-500 dark:text-slate-400">
                        {applicant.email}
                      </div>
                    </td>
                    <td className="border-b border-slate-100 px-3 py-3 text-slate-700 dark:border-slate-800 dark:text-slate-300">
                      {applicant.role}
                    </td>
                    <td className="border-b border-slate-100 px-3 py-3 text-slate-700 dark:border-slate-800 dark:text-slate-300">
                      {applicant.date}
                    </td>
                    <td className="border-b border-slate-100 px-3 py-3 text-slate-700 dark:border-slate-800 dark:text-slate-300">
                      {applicant.employment}
                    </td>
                    <td className="border-b border-slate-100 px-3 py-3 dark:border-slate-800">
                      <span
                        className={`inline-flex rounded px-2 py-1 text-[11px] font-medium text-slate-900 ${
                          applicant.status === "Interview"
                            ? "bg-accent-300"
                            : applicant.status === "Hired"
                              ? "bg-brand-200"
                              : "bg-brand-100"
                        }`}
                      >
                        {applicant.status}
                      </span>
                    </td>
                    <td className="border-b border-slate-100 px-3 py-3 dark:border-slate-800">
                      <div
                        role="img"
                        aria-label={`Score ${applicant.score}%`}
                        className="flex h-8 w-8 items-center justify-center rounded-full p-[3px]"
                        style={{
                          background: `conic-gradient(#afb7ff ${applicant.score}%, #f3f3f3 ${applicant.score}% 100%)`,
                        }}
                      >
                        <span className="flex h-full w-full items-center justify-center rounded-full bg-white text-[10px] font-medium text-slate-900 dark:bg-slate-900 dark:text-white">
                          {applicant.score}
                        </span>
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>

        <Card className="min-w-0 rounded-xl border-0 bg-[#F7F8F6] p-4 shadow-none dark:bg-slate-800/60">
          <div className="mb-4 flex items-center justify-between">
            <h2 className="text-base font-semibold leading-5 text-slate-900 dark:text-white">
              Recent Activity
            </h2>
            <HugeiconsIcon
              icon={MoreHorizontalIcon}
              size={22}
              className="text-slate-500"
            />
          </div>
          <div className="space-y-5">
            {activityGroups.map((group) => (
              <section key={group.label} className="space-y-3">
                <h3 className="text-sm text-slate-700 dark:text-slate-300">
                  {group.label}
                </h3>
                <div className="space-y-3">
                  {group.events.map((event) => {
                    const ActivityIcon = event.icon;
                    return (
                      <div key={`${group.label}-${event.time}`} className="flex gap-3">
                        <span className={`flex h-8 w-8 shrink-0 items-center justify-center rounded-full ${event.color}`}>
                          <ActivityIcon className="h-4 w-4 text-slate-900" />
                        </span>
                        <div className="min-w-0">
                          <p className="text-[11px] leading-[17px] text-slate-700 dark:text-slate-300">
                            {event.text}
                          </p>
                          <span className="text-[10px] text-slate-500 dark:text-slate-400">
                            {event.time}
                          </span>
                        </div>
                      </div>
                    );
                  })}
                </div>
              </section>
            ))}
          </div>
        </Card>
      </div>

      {/* Due and receipts */}
      <div className="grid w-full grid-cols-1 gap-5 xl:grid-cols-[minmax(0,2fr)_minmax(300px,1fr)]">
        <div className="min-w-0">
          <Card className="rounded-xl border-0 bg-[#F7F8F6] p-4 shadow-none dark:bg-slate-800/60">
            <div className="flex items-center justify-between gap-3 border-b border-slate-200/70 pb-3 dark:border-slate-700">
              <div className="flex min-w-0 items-center gap-3">
                <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-brand-200 text-slate-900">
                  <CalendarCheck className="h-5 w-5" />
                </span>
                <div>
                  <h3 className="text-base font-semibold leading-5 text-slate-900 dark:text-white">
                    Today's Due Recovery Queue
                  </h3>
                  <span className="text-xs text-slate-500 dark:text-slate-400">
                    {dueItems.length} members scheduled for weekly collection
                  </span>
                </div>
              </div>

              <Button
                variant="outline"
                size="sm"
                className="text-xs h-8"
                onClick={() => navigate("/admin/due")}
              >
                View Full Queue ({dueItems.length})
              </Button>
            </div>

            <div className="mt-2 divide-y divide-slate-200/70 dark:divide-slate-700">
              {dueItems.slice(0, 5).map((item) => (
                <div
                  key={item.customer.id}
                  className="flex flex-col justify-between gap-3 rounded-lg px-2 py-3 transition-colors hover:bg-white/70 dark:hover:bg-slate-700/50 sm:flex-row sm:items-center"
                >
                  <div className="flex items-center gap-3">
                    <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-brand-200 text-xs font-bold text-slate-900">
                      {getInitials(item.customer.name)}
                    </div>
                    <div>
                      <div className="text-sm font-semibold text-slate-900 dark:text-white">
                        {item.customer.name}
                      </div>
                      <div className="text-[11px] text-slate-500 dark:text-slate-400">
                        {item.customer.customerId} • {item.customer.phone}
                      </div>
                    </div>
                  </div>

                  <div className="flex items-center justify-between sm:justify-end gap-4 text-xs">
                    <div className="text-right">
                      <div className="font-semibold financial-value text-slate-900 dark:text-white">
                        {formatCurrency(item.totalDue)}
                      </div>
                      <span className="text-[11px] text-slate-500 dark:text-slate-400">
                        Loan: {formatCurrency(item.installment.expected)} + Sav: {formatCurrency(item.savingsAccount.monthlyContribution / 4)}
                      </span>
                    </div>

                    <Button
                      size="sm"
                      variant="default"
                      className="h-8 bg-accent-300 text-xs font-semibold text-slate-900 hover:bg-accent-500"
                      onClick={() => handleCollectCustomer(item.customer.id)}
                    >
                      <HandCoins className="mr-1 h-3.5 w-3.5" /> Collect
                    </Button>
                  </div>
                </div>
              ))}
            </div>
          </Card>
        </div>

        <div className="min-w-0">
          <Card className="rounded-xl border-0 bg-[#F7F8F6] p-4 shadow-none dark:bg-slate-800/60">
            <div className="flex items-center justify-between gap-3 border-b border-slate-200/70 pb-3 dark:border-slate-700">
              <div className="flex items-center gap-2">
                <span className="flex h-10 w-10 items-center justify-center rounded-full bg-accent-300 text-slate-900">
                  <Receipt className="h-5 w-5" />
                </span>
                <h3 className="text-base font-semibold leading-5 text-slate-900 dark:text-white">
                  Recent Receipts
                </h3>
              </div>
              <Badge variant="default" className="text-[10px]">Real-time</Badge>
            </div>

            <div className="mt-2 divide-y divide-slate-200/70 dark:divide-slate-700">
              {todayCollections.map((col) => {
                const cust = customers.find((c) => c.id === col.customerId);
                return (
                  <div key={col.id} className="flex items-center justify-between gap-3 px-2 py-3 text-xs">
                    <div>
                      <div className="font-mono font-bold text-brand-800 dark:text-brand-300 text-[11px]">
                        {col.receiptNo}
                      </div>
                      <div className="text-[11px] text-slate-700 dark:text-slate-300 font-medium">
                        {cust?.name || "Customer"}
                      </div>
                      <span className="text-[11px] text-slate-500 dark:text-slate-400">
                        {formatTime(col.collectedAt)}
                      </span>
                    </div>

                    <div className="text-right">
                      <div className="font-bold financial-value text-slate-900 dark:text-white text-xs">
                        {formatCurrency(col.totalAmount)}
                      </div>
                      <span className="text-[10px] text-emerald-600 dark:text-emerald-400 capitalize">
                        {col.paymentMethod.replace("_", " ")}
                      </span>
                    </div>
                  </div>
                );
              })}
            </div>
          </Card>
        </div>
      </div>

      {/* Collection Modal Trigger */}
      <CombinedCollectionModal
        isOpen={isCollectModalOpen}
        onClose={() => setIsCollectModalOpen(false)}
        preselectedCustomerId={selectedCustomerIdForCollect || undefined}
      />
    </div>
    </ErrorBoundary>
  );
};
