import React from "react";
import { NavLink, useLocation } from "react-router-dom";
import { useAuthStore, useLoanStore, useOrgStore } from "@/store";
import {
  LayoutDashboard,
  Users,
  CreditCard,
  PiggyBank,
  CalendarCheck,
  Building2,
  UserCheck,
  FileText,
  Settings,
  Receipt,
  LogOut,
  ChevronLeft,
  ChevronRight,
  ChevronDown,
  HandCoins,
  ShieldCheck,
  UserGroup,
  UserShield,
  Vault,
  FileCheck2,
  CircleDollarSign,
  Home,
  Handshake,
  BadgeCheck,
  MoneySend,
  ClockAlert,
  Bank,
  Notebook,
  Audit,
  Sparkles,
} from "@/lib/icons";
import type { LucideIcon } from "@/lib/icons";
import { cn } from "@/lib/cn";
import { Button } from "@/components/ui/button";

interface SidebarProps {
  isCollapsed: boolean;
  setIsCollapsed: (v: boolean) => void;
  onOpenCollectionModal: () => void;
}

interface NavItem {
  label: string;
  path: string;
  icon: LucideIcon;
  badge?: number;
}

interface NavSection {
  title: string;
  items: NavItem[];
}

export const Sidebar: React.FC<SidebarProps> = ({
  isCollapsed,
  setIsCollapsed,
  onOpenCollectionModal,
}) => {
  const { user, logout } = useAuthStore();
  const org = useOrgStore((s) => s.settings);
  const pendingLoans = useLoanStore((s) => s.loans.filter((l) => l.status === "pending").length);
  const overdueLoans = useLoanStore((s) => s.loans.filter((l) => l.status === "overdue").length);
  const location = useLocation();

  const role = user?.role || "admin";

  const adminSections: NavSection[] = [
    {
      title: "Overview",
      items: [
        { label: "Dashboard", path: "/admin/dashboard", icon: LayoutDashboard },
      ],
    },
    {
      title: "Client Management",
      items: [
        { label: "Customers", path: "/admin/customers", icon: Users },
        { label: "Groups", path: "/admin/groups", icon: UserGroup },
        { label: "Guarantors", path: "/admin/guarantors", icon: UserShield },
        { label: "Collateral", path: "/admin/collateral", icon: Vault },
      ],
    },
    {
      title: "Financing",
      items: [
        { label: "Financing Applications", path: "/admin/financing-applications", icon: FileCheck2 },
        { label: "Murabaha", path: "/admin/murabaha", icon: CircleDollarSign },
        { label: "Ijara", path: "/admin/ijara", icon: Home },
        { label: "Musharaka", path: "/admin/musharaka", icon: Handshake },
        { label: "Loans", path: "/admin/loans", icon: CreditCard },
        { label: "Approvals", path: "/admin/approvals", icon: BadgeCheck, badge: pendingLoans },
      ],
    },
    {
      title: "Operations",
      items: [
        { label: "Disbursements", path: "/admin/disbursements", icon: MoneySend },
        { label: "Collections", path: "/admin/due", icon: HandCoins },
        { label: "Repayment Schedules", path: "/admin/schedules", icon: CalendarCheck },
        { label: "Arrears & Overdue", path: "/admin/arrears", icon: ClockAlert, badge: overdueLoans },
      ],
    },
    {
      title: "Financial Management",
      items: [
        { label: "Savings", path: "/admin/savings", icon: PiggyBank },
        { label: "Cash & Treasury", path: "/admin/treasury", icon: Bank },
        { label: "General Ledger", path: "/admin/ledger", icon: Notebook },
        { label: "Financial Reports", path: "/admin/reports", icon: FileText },
      ],
    },
    {
      title: "Administration",
      items: [
        { label: "Branches", path: "/admin/branches", icon: Building2 },
        { label: "Staff & Roles", path: "/admin/staff", icon: UserCheck },
        { label: "Audit Logs", path: "/admin/audit-logs", icon: Audit },
        { label: "Organization Settings", path: "/admin/settings", icon: Settings },
      ],
    },
  ];

  const staffNav: NavItem[] = [
    { label: "Today's Work", path: "/staff/dashboard", icon: LayoutDashboard },
    { label: "Due Collection", path: "/staff/due", icon: CalendarCheck },
    { label: "Find Customer", path: "/staff/customers", icon: Users },
    { label: "Collections", path: "/staff/collections", icon: Receipt },
    { label: "Officer Profile", path: "/staff/profile", icon: ShieldCheck },
  ];

  const customerNav: NavItem[] = [
    { label: "Overview", path: "/customer/overview", icon: LayoutDashboard },
    { label: "My Loan", path: "/customer/loan", icon: CreditCard },
    { label: "My Savings", path: "/customer/savings", icon: PiggyBank },
    { label: "Receipts", path: "/customer/receipts", icon: Receipt },
    { label: "Member Profile", path: "/customer/profile", icon: ShieldCheck },
  ];

  const flatNavItems = role === "staff" ? staffNav : customerNav;
  const sections = role === "admin" ? adminSections : [{ title: "", items: flatNavItems }];

  const isItemActive = (path: string) =>
    location.pathname === path || location.pathname.startsWith(path + "/");

  // Section containing the active route starts open; others start collapsed.
  const [openSections, setOpenSections] = React.useState<Record<string, boolean>>(() =>
    Object.fromEntries(
      sections.map((s) => [s.title, s.items.some((i) => isItemActive(i.path))])
    )
  );

  const toggleSection = (title: string) =>
    setOpenSections((prev) => ({ ...prev, [title]: !prev[title] }));

  const renderNavItem = (item: NavItem) => {
    const Icon = item.icon;
    const isActive = isItemActive(item.path);
    return (
      <NavLink
        key={item.path}
        to={item.path}
        className={cn(
          "flex items-center gap-3 rounded-xl px-3 py-2.5 text-xs font-medium transition-all duration-150 relative",
          isActive
            ? "bg-brand-100 text-slate-900 font-semibold shadow-xs dark:bg-brand-900/40 dark:text-brand-100"
            : "text-slate-600 hover:bg-slate-100 hover:text-slate-900 dark:text-slate-400 dark:hover:bg-slate-800/60 dark:hover:text-slate-200",
          isCollapsed && "justify-center px-0"
        )}
        title={isCollapsed ? item.label : undefined}
      >
        <Icon className={cn("h-4 w-4 shrink-0", isActive ? "text-brand-700 dark:text-brand-200" : "text-slate-500 dark:text-slate-400")} />
        {!isCollapsed && <span className="flex-1 truncate leading-tight">{item.label}</span>}
        {!isCollapsed && item.badge != null && item.badge > 0 && (
          <span className="flex h-4 min-w-4 items-center justify-center rounded-full bg-red-500 px-1 text-[10px] font-bold text-white">
            {item.badge}
          </span>
        )}
      </NavLink>
    );
  };

  return (
    <aside
      className={cn(
        "relative flex flex-col border-r border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900 transition-all duration-300 z-30",
        isCollapsed ? "w-16" : "w-64"
      )}
    >
      {/* Brand Header */}
      <div className="flex h-16 items-center justify-between px-4 border-b border-slate-100 dark:border-slate-800">
        {!isCollapsed ? (
          <NavLink
            to={role === "admin" ? "/admin/dashboard" : role === "staff" ? "/staff/dashboard" : "/customer/overview"}
            className="flex items-center gap-2.5 overflow-hidden group cursor-pointer hover:opacity-90 transition-opacity"
            title={`Go to ${role} dashboard`}
          >
            <img src="/logo.svg" className="h-9 w-9 shrink-0 object-contain group-hover:scale-105 transition-transform" alt="Easy MFI Logo" />
            <div className="flex flex-col truncate">
              <span className="font-bold text-sm text-slate-900 dark:text-white truncate group-hover:text-brand-700 dark:group-hover:text-brand-400 transition-colors">
                Easy MFI
              </span>
              <span className="text-[10px] text-brand-700 dark:text-brand-400 font-medium truncate">
                {org.name}
              </span>
            </div>
          </NavLink>
        ) : (
          <NavLink
            to={role === "admin" ? "/admin/dashboard" : role === "staff" ? "/staff/dashboard" : "/customer/overview"}
            className="mx-auto block group cursor-pointer"
            title={`Go to ${role} dashboard`}
          >
            <img src="/logo.svg" className="h-8 w-8 object-contain group-hover:scale-110 transition-transform" alt="Easy MFI Logo" />
          </NavLink>
        )}

        <button
          onClick={() => setIsCollapsed(!isCollapsed)}
          className="hidden md:flex h-6 w-6 items-center justify-center rounded-md text-slate-400 hover:bg-slate-100 hover:text-slate-700 dark:hover:bg-slate-800"
          title={isCollapsed ? "Expand Sidebar" : "Collapse Sidebar"}
        >
          {isCollapsed ? <ChevronRight className="h-4 w-4" /> : <ChevronLeft className="h-4 w-4" />}
        </button>
      </div>

      {/* Primary Action Button (Admin/Staff only) */}
      {role !== "customer" && (
        <div className="p-3">
          <Button
            onClick={onOpenCollectionModal}
            className={cn(
              "w-full bg-accent-300 hover:bg-accent-500 text-slate-950 shadow-xs font-semibold gap-2 transition-all",
              isCollapsed ? "p-0 h-10 w-10 justify-center mx-auto" : "h-11 justify-start px-3.5"
            )}
            title="Collect Payment"
          >
            <HandCoins className="h-5 w-5 shrink-0 text-slate-900" />
            {!isCollapsed && (
              <div className="flex flex-col text-left leading-tight">
                <span className="text-xs font-bold">+ New Collection</span>
              </div>
            )}
          </Button>
        </div>
      )}

      {/* Navigation List */}
      <div className="flex-1 overflow-y-auto px-3 py-2 space-y-1">
        {role !== "admin" && !isCollapsed && (
          <div className="px-2 pb-1 text-[10px] font-bold uppercase tracking-wider text-slate-400 dark:text-slate-500">
            {role === "staff" ? "Field Operations" : "Self Service"}
          </div>
        )}

        {sections.map((section) => {
          const isOpen = section.title === "" || isCollapsed || openSections[section.title];
          return (
            <div key={section.title || "nav"} className={cn(role === "admin" && "mb-1")}>
              {section.title !== "" && !isCollapsed && (
                <button
                  onClick={() => toggleSection(section.title)}
                  className="flex w-full items-center justify-between px-2 py-1.5 text-[10px] font-bold uppercase tracking-wider text-slate-400 hover:text-slate-600 dark:text-slate-500 dark:hover:text-slate-300 transition-colors"
                >
                  <span>{section.title}</span>
                  <ChevronDown
                    className={cn("h-3 w-3 transition-transform duration-150", !isOpen && "-rotate-90")}
                  />
                </button>
              )}
              {isOpen && (
                <div className={cn("space-y-1", section.title !== "" && !isCollapsed && "ml-0")}>
                  {section.items.map(renderNavItem)}
                </div>
              )}
            </div>
          );
        })}
      </div>

      {/* SaaS Subscription Card (Admin only) */}
      {role === "admin" && !isCollapsed && (
        <div className="px-3 pb-2">
          <div className="rounded-xl bg-accent-50 p-3.5 dark:bg-accent-300/10 border border-accent-100 dark:border-accent-300/20">
            <div className="flex items-center gap-1.5 text-xs font-bold text-slate-900 dark:text-slate-100">
              <Sparkles className="h-3.5 w-3.5 text-accent-600" />
              Grow with Easy MFI
            </div>
            <p className="mt-1.5 text-[10px] leading-snug text-slate-600 dark:text-slate-400">
              Manage your institution, financing operations and financial performance from one platform.
            </p>
            <NavLink
              to="/admin/settings"
              className="mt-2.5 inline-flex h-7 items-center justify-center rounded-md bg-accent-300 px-3 text-[11px] font-bold text-slate-950 hover:bg-accent-500 transition-colors"
            >
              Manage Subscription
            </NavLink>
          </div>
        </div>
      )}

      {/* Organization Identity */}
      {!isCollapsed && (
        <div className="flex items-center gap-2.5 px-4 py-2 border-t border-slate-100 dark:border-slate-800">
          <div className="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400">
            <Building2 className="h-3.5 w-3.5" />
          </div>
          <div className="flex flex-col overflow-hidden leading-tight">
            <span className="truncate text-xs font-semibold text-slate-800 dark:text-slate-200">{org.name}</span>
            <span className="text-[10px] uppercase tracking-wider text-slate-400 dark:text-slate-500">Organization</span>
          </div>
        </div>
      )}

      {/* Persona Quick Switcher in Sidebar */}
      {!isCollapsed && (
        <div className="px-3 pt-2 pb-1 border-t border-slate-100 dark:border-slate-800">
          <div className="text-[10px] font-bold uppercase tracking-wider text-slate-400 dark:text-slate-500 mb-1 px-1">
            Switch Persona
          </div>
          <div className="grid grid-cols-3 gap-1 bg-slate-50 dark:bg-slate-800/40 p-1 rounded-xl">
            <button
              onClick={() => {
                useAuthStore.getState().login("admin");
              }}
              className={cn(
                "py-1 px-1.5 text-[11px] rounded-lg font-medium transition-colors text-center cursor-pointer",
                role === "admin"
                  ? "bg-brand-700 text-white font-bold shadow-xs"
                  : "text-slate-600 hover:bg-white dark:text-slate-400 dark:hover:bg-slate-700"
              )}
            >
              Admin
            </button>
            <button
              onClick={() => {
                useAuthStore.getState().login("staff");
              }}
              className={cn(
                "py-1 px-1.5 text-[11px] rounded-lg font-medium transition-colors text-center cursor-pointer",
                role === "staff"
                  ? "bg-brand-700 text-white font-bold shadow-xs"
                  : "text-slate-600 hover:bg-white dark:text-slate-400 dark:hover:bg-slate-700"
              )}
            >
              Staff
            </button>
            <button
              onClick={() => {
                useAuthStore.getState().login("customer", "CUS-1024");
              }}
              className={cn(
                "py-1 px-1.5 text-[11px] rounded-lg font-medium transition-colors text-center cursor-pointer",
                role === "customer"
                  ? "bg-brand-700 text-white font-bold shadow-xs"
                  : "text-slate-600 hover:bg-white dark:text-slate-400 dark:hover:bg-slate-700"
              )}
            >
              Member
            </button>
          </div>
        </div>
      )}

      {/* User Footer */}
      <div className="border-t border-slate-100 p-3 dark:border-slate-800">
        <div
          className={cn(
            "flex items-center gap-2.5 rounded-xl bg-slate-50 p-2 dark:bg-slate-800/50",
            isCollapsed && "justify-center p-1.5"
          )}
        >
          <NavLink
            to={`/${role}/profile`}
            className="flex items-center gap-2.5 flex-1 overflow-hidden group cursor-pointer"
            title="View User Profile"
          >
            <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-brand-100 text-brand-800 font-bold text-xs group-hover:bg-brand-700 group-hover:text-white transition-colors dark:bg-brand-950 dark:text-brand-300">
              {user?.name?.substring(0, 2).toUpperCase() || "U"}
            </div>

            {!isCollapsed && (
              <div className="flex flex-1 flex-col overflow-hidden leading-tight">
                <span className="text-xs font-semibold text-slate-800 dark:text-slate-200 group-hover:text-brand-700 dark:group-hover:text-brand-400 truncate transition-colors">
                  {user?.name}
                </span>
                <span className="text-[10px] text-slate-500 uppercase tracking-wider">
                  {user?.role} portal
                </span>
              </div>
            )}
          </NavLink>

          {!isCollapsed && (
            <button
              onClick={logout}
              className="text-slate-400 hover:text-rose-600 p-1 rounded-md transition-colors"
              title="Logout"
            >
              <LogOut className="h-4 w-4" />
            </button>
          )}
        </div>
      </div>
    </aside>
  );
};
