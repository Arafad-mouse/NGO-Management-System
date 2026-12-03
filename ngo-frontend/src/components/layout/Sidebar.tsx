import React from "react";
import { OrganizationSwitcher, useClerk } from "@clerk/react";
import { NavLink, useLocation, useNavigate } from "react-router-dom";
import { useAuthStore, useLoanStore } from "@/store";
import {
  Sidebar,
  SidebarContent,
  SidebarFooter,
  SidebarHeader,
  SidebarMenu,
  SidebarMenuButton,
  SidebarMenuItem,
  useSidebar,
  Collapsible,
  CollapsibleContent,
  CollapsibleTrigger,
} from "@/components/ui/sidebar";
import {
  LayoutDashboard,
  Users,
  CreditCard,
  PiggyBank,
  Settings,
  Receipt,
  Calculator,
  ChevronDown,
  ChevronRight,
  ShieldCheck,
  UserShield,
  Vault,
  FileCheck2,
  MoneySend,
  HelpCircle,
  LogOut,
} from "@/lib/icons";
import type { LucideIcon } from "@/lib/icons";
import { cn } from "@/lib/cn";

interface NavItem {
  label: string;
  path: string;
  badge?: number;
}

interface NavGroup {
  label: string;
  icon: LucideIcon;
  path?: string; // standalone link when no children
  badge?: number;
  children?: NavItem[];
}

const iconCls = (active: boolean) =>
  cn("h-4 w-4 shrink-0", active ? "text-slate-950" : "text-slate-500 dark:text-slate-400");

const badgeCls =
  "flex h-4.5 min-w-4.5 items-center justify-center rounded-md bg-slate-900 px-1 text-[10px] font-bold text-white dark:bg-white dark:text-slate-900";

const subLinkCls = (active: boolean) =>
  cn(
    "flex h-8 items-center rounded-lg px-3 text-sm transition-colors",
    active
      ? "bg-accent-300 font-bold text-slate-950"
      : "font-medium text-slate-500 hover:bg-slate-100 hover:text-slate-800 dark:text-slate-400 dark:hover:bg-slate-800 dark:hover:text-slate-200"
  );

export const AppSidebar: React.FC = () => {
  const { user, logout } = useAuthStore();
  const { setOpenMobile, state: sidebarState } = useSidebar();
  const { signOut } = useClerk();
  const navigate = useNavigate();
  const pendingLoans = useLoanStore((s) => s.loans.filter((l) => l.status === "pending").length);
  const overdueLoans = useLoanStore((s) => s.loans.filter((l) => l.status === "overdue").length);
  const location = useLocation();
  const role = user?.role || "admin";
  const collapsed = sidebarState === "collapsed";

  const adminNav: NavGroup[] = [
    { label: "Dashboard", icon: LayoutDashboard, path: "/admin/dashboard" },
    {
      label: "Client Management",
      icon: Users,
      children: [
        { label: "Customers", path: "/admin/customers" },
        { label: "KYC Review", path: "/admin/kyc-review" },
        { label: "Guarantors", path: "/admin/guarantors" },
        { label: "Collateral", path: "/admin/collateral" },
      ],
    },
    {
      label: "Financing",
      icon: CreditCard,
      children: [
        { label: "Financing Applications", path: "/admin/financing-applications" },
        { label: "Loans", path: "/admin/loans" },
        { label: "Approvals", path: "/admin/approvals", badge: pendingLoans },
      ],
    },
    {
      label: "Operations",
      icon: MoneySend,
      children: [
        { label: "Disbursements", path: "/admin/disbursements" },
        { label: "Collections", path: "/admin/due" },
        { label: "Repayment Schedules", path: "/admin/schedules" },
        { label: "Arrears & Overdue", path: "/admin/arrears", badge: overdueLoans },
      ],
    },
    {
      label: "Financial Management",
      icon: PiggyBank,
      children: [
        { label: "Savings", path: "/admin/savings" },
        { label: "Cash & Treasury", path: "/admin/treasury" },
        { label: "General Ledger", path: "/admin/ledger" },
        { label: "Financial Reports", path: "/admin/reports" },
      ],
    },
    {
      label: "Accounting",
      icon: Calculator,
      children: [
        { label: "Chart of Accounts", path: "/admin/accounting/accounts" },
        { label: "Journal Entries", path: "/admin/accounting/journals" },
        { label: "Fiscal Periods", path: "/admin/accounting/periods" },
        { label: "Trial Balance", path: "/admin/accounting/trial-balance" },
      ],
    },
    {
      label: "Administration",
      icon: Settings,
      children: [
        { label: "Branches", path: "/admin/branches" },
        { label: "Staff & Roles", path: "/admin/staff" },
        { label: "Audit Logs", path: "/admin/audit-logs" },
        { label: "Organization Settings", path: "/admin/settings" },
      ],
    },
  ];

  const staffNav: NavGroup[] = [
    { label: "Today's Work", icon: LayoutDashboard, path: "/staff/dashboard" },
    { label: "Due Collection", icon: MoneySend, path: "/staff/due" },
    { label: "Find Customer", icon: Users, path: "/staff/customers" },
    { label: "Guarantors", icon: UserShield, path: "/staff/guarantors" },
    { label: "Collateral", icon: Vault, path: "/staff/collateral" },
    { label: "Financing Applications", icon: FileCheck2, path: "/staff/financing-applications" },
    { label: "Collections", icon: Receipt, path: "/staff/collections" },
    { label: "Officer Profile", icon: ShieldCheck, path: "/staff/profile" },
  ];

  const customerNav: NavGroup[] = [
    { label: "Overview", icon: LayoutDashboard, path: "/customer/overview" },
    { label: "My Loan", icon: CreditCard, path: "/customer/loan" },
    { label: "My Savings", icon: PiggyBank, path: "/customer/savings" },
    { label: "Receipts", icon: Receipt, path: "/customer/receipts" },
    { label: "Member Profile", icon: ShieldCheck, path: "/customer/profile" },
  ];

  const nav: NavGroup[] = role === "admin" ? adminNav : role === "staff" ? staffNav : customerNav;

  const isActive = (path: string) =>
    location.pathname === path || location.pathname.startsWith(path + "/");
  const groupActive = (g: NavGroup) =>
    g.path ? isActive(g.path) : (g.children ?? []).some((c) => isActive(c.path));

  const [openGroups, setOpenGroups] = React.useState<Record<string, boolean>>(() =>
    Object.fromEntries(nav.map((g) => [g.label, groupActive(g)]))
  );

  const closeMobile = () => setOpenMobile(false);

  const profileCompleteness = Math.round(
    ([user?.name, user?.email, user?.phone].filter(Boolean).length / 3) * 100
  );

  const renderGroup = (group: NavGroup) => {
    const Icon = group.icon;
    const active = groupActive(group);

    if (collapsed) {
      const path = group.path ?? group.children![0].path;
      return (
        <SidebarMenuItem key={group.label}>
          <SidebarMenuButton asChild isActive={active} tooltip={group.label}>
            <NavLink to={path} onClick={closeMobile} aria-label={group.label}>
              <Icon className={iconCls(active)} />
            </NavLink>
          </SidebarMenuButton>
          {group.badge != null && group.badge > 0 && (
            <span className={cn(badgeCls, "absolute right-0 top-0")}>{group.badge}</span>
          )}
        </SidebarMenuItem>
      );
    }

    if (!group.children) {
      return (
        <SidebarMenuItem key={group.label}>
          <SidebarMenuButton asChild isActive={active} tooltip={group.label}>
            <NavLink to={group.path!} onClick={closeMobile} aria-label={group.label}>
              <Icon className={iconCls(active)} />
              <span>{group.label}</span>
            </NavLink>
          </SidebarMenuButton>
          {group.badge != null && group.badge > 0 && (
            <span className={cn(badgeCls, "absolute right-2.5 top-1.5")}>{group.badge}</span>
          )}
        </SidebarMenuItem>
      );
    }

    const open = openGroups[group.label] ?? active;
    return (
      <Collapsible
        key={group.label}
        open={open}
        onOpenChange={(v) => setOpenGroups((p) => ({ ...p, [group.label]: v }))}
      >
        <SidebarMenuItem>
          <SidebarMenuButton asChild tooltip={group.label}>
            <CollapsibleTrigger aria-label={group.label}>
              <Icon className={iconCls(false)} />
              <span>{group.label}</span>
              <ChevronDown
                className={cn(
                  "ml-auto h-3.5 w-3.5 text-slate-400 transition-transform duration-150",
                  !open && "-rotate-90"
                )}
              />
            </CollapsibleTrigger>
          </SidebarMenuButton>
          {group.badge != null && group.badge > 0 && (
            <span className={cn(badgeCls, "absolute right-8 top-1.5")}>{group.badge}</span>
          )}
          <CollapsibleContent>
            <ul className="ml-[13px] mt-0.5 space-y-0.5 border-l border-slate-200 pl-2.5 dark:border-slate-800">
              {group.children.map((child) => (
                <li key={child.path} className="relative">
                  <NavLink
                    to={child.path}
                    onClick={closeMobile}
                    className={subLinkCls(isActive(child.path))}
                  >
                    <span className="truncate">{child.label}</span>
                    {child.badge != null && child.badge > 0 && (
                      <span className={cn(badgeCls, "ml-auto")}>{child.badge}</span>
                    )}
                  </NavLink>
                </li>
              ))}
            </ul>
          </CollapsibleContent>
        </SidebarMenuItem>
      </Collapsible>
    );
  };

  return (
    <Sidebar collapsible="icon">
      <SidebarHeader>
        <SidebarMenu>
          <SidebarMenuItem>
            {collapsed ? (
              <img src="/logo.svg" className="mx-auto h-7 w-7 object-contain" alt="Easy MFI" />
            ) : import.meta.env.VITE_CLERK_PUBLISHABLE_KEY ? (
              <OrganizationSwitcher
                afterSelectOrganizationUrl="/"
                afterCreateOrganizationUrl="/onboarding/setup"
              />
            ) : (
              <SidebarMenuButton asChild>
                <NavLink
                  to={
                    role === "admin"
                      ? "/admin/dashboard"
                      : role === "staff"
                      ? "/staff/dashboard"
                      : "/customer/overview"
                  }
                >
                  <img src="/logo.svg" className="h-8 w-8 object-contain" alt="Easy MFI Logo" />
                  <span className="font-bold text-slate-900 dark:text-white">Easy MFI</span>
                  <ChevronRight className="ml-auto h-4 w-4 text-slate-400" />
                </NavLink>
              </SidebarMenuButton>
            )}
          </SidebarMenuItem>
        </SidebarMenu>
      </SidebarHeader>

      <SidebarContent>
        <div className={cn("pt-1", collapsed ? "px-1" : "px-2")}>
          <SidebarMenu>{nav.map(renderGroup)}</SidebarMenu>
        </div>
      </SidebarContent>

      <SidebarFooter>
        {role === "admin" && (
          <SidebarMenu>
            <SidebarMenuItem>
              <SidebarMenuButton asChild tooltip="Help center">
                <NavLink to="/admin/help" onClick={closeMobile}>
                  <HelpCircle className="h-4 w-4 shrink-0 text-slate-500 dark:text-slate-400" />
                  {!collapsed && <span>Help center</span>}
                </NavLink>
              </SidebarMenuButton>
            </SidebarMenuItem>
          </SidebarMenu>
        )}

        <div className="border-t border-slate-200 pt-3 dark:border-slate-800">
          <div
            role="link"
            tabIndex={0}
            onClick={() => {
              closeMobile();
              navigate(`/${role}/profile`);
            }}
            onKeyDown={(e) => e.key === "Enter" && navigate(`/${role}/profile`)}
            className={cn("group flex cursor-pointer items-center gap-2.5 rounded-lg px-1.5 py-1 transition-colors", collapsed && "justify-center")}
            title={`${user?.name} · ${user?.role} portal`}
          >
            <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-slate-900 text-[11px] font-bold text-white dark:bg-white dark:text-slate-900">
              {user?.name?.substring(0, 2).toUpperCase() || "U"}
            </div>
            {!collapsed && (
              <>
                <div className="flex min-w-0 flex-1 flex-col leading-tight">
                  <span className="truncate text-xs font-bold text-slate-900 transition-colors group-hover:text-brand-700 dark:text-white dark:group-hover:text-brand-300">
                    {user?.name}
                  </span>
                  <span className="truncate text-[10px] text-slate-500">{user?.email}</span>
                </div>
                <button
                  onClick={(e) => {
                    e.stopPropagation();
                    if (import.meta.env.VITE_CLERK_PUBLISHABLE_KEY) {
                      void signOut().then(logout);
                    } else {
                      logout();
                    }
                  }}
                  className="shrink-0 rounded-md p-1 text-slate-400 transition-colors hover:text-rose-600"
                  title="Sign out"
                  aria-label="Sign out"
                >
                  <LogOut className="h-3.5 w-3.5" />
                </button>
                <ChevronRight className="h-4 w-4 shrink-0 text-slate-400" />
              </>
            )}
          </div>
          {!collapsed && (
            <div className="px-1.5 pb-1 pt-2">
              <div className="h-1 w-full rounded-full bg-slate-200 dark:bg-slate-700">
                <div
                  className="h-1 rounded-full bg-accent-500 transition-all"
                  style={{ width: `${profileCompleteness}%` }}
                />
              </div>
              <div className="mt-1.5 flex items-center justify-between text-[10px] font-semibold text-slate-500">
                <span>Complete your profile</span>
                <span className="text-slate-700 dark:text-slate-300">{profileCompleteness}%</span>
              </div>
            </div>
          )}
        </div>
      </SidebarFooter>
    </Sidebar>
  );
};
