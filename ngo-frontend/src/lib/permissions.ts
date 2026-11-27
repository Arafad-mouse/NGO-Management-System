// ============================================================
// Granular Role-Based Access Control (RBAC) & Permission Engine
// ============================================================

export type SystemModule =
  | "customers"
  | "loans"
  | "savings"
  | "collections"
  | "branches"
  | "staff"
  | "reports"
  | "settings"
  | "audit";

export type PermissionAction = "view" | "create" | "edit" | "delete" | "approve" | "export" | "reverse";

export interface RolePermission {
  module: SystemModule;
  actions: PermissionAction[];
}

export interface CustomRole {
  id: string;
  name: string;
  description: string;
  isSystemRole?: boolean;
  permissions: RolePermission[];
  createdAt: string;
}

// ─── PRE-CONFIGURED DEFAULT SYSTEM ROLES ─────────────────────
export const DEFAULT_SYSTEM_ROLES: CustomRole[] = [
  {
    id: "role-admin",
    name: "Super Administrator / Executive Director",
    description: "Complete unconstrained governance across all financial ledgers, audit trails, and staff appointments.",
    isSystemRole: true,
    createdAt: "2026-01-01T00:00:00Z",
    permissions: [
      { module: "customers", actions: ["view", "create", "edit", "delete"] },
      { module: "loans", actions: ["view", "create", "edit", "delete", "approve"] },
      { module: "savings", actions: ["view", "create", "edit", "delete"] },
      { module: "collections", actions: ["view", "create", "edit", "delete", "reverse"] },
      { module: "branches", actions: ["view", "create", "edit", "delete"] },
      { module: "staff", actions: ["view", "create", "edit", "delete"] },
      { module: "reports", actions: ["view", "export"] },
      { module: "settings", actions: ["view", "edit"] },
      { module: "audit", actions: ["view", "export"] },
    ],
  },
  {
    id: "role-manager",
    name: "Branch Manager",
    description: "Oversees branch credit disbursements, approvals, customer portfolios, and staff monitoring.",
    isSystemRole: true,
    createdAt: "2026-01-01T00:00:00Z",
    permissions: [
      { module: "customers", actions: ["view", "create", "edit"] },
      { module: "loans", actions: ["view", "create", "edit", "approve"] },
      { module: "savings", actions: ["view", "create", "edit"] },
      { module: "collections", actions: ["view", "create", "edit", "reverse"] },
      { module: "branches", actions: ["view"] },
      { module: "staff", actions: ["view"] },
      { module: "reports", actions: ["view", "export"] },
      { module: "settings", actions: ["view"] },
      { module: "audit", actions: ["view"] },
    ],
  },
  {
    id: "role-officer",
    name: "Field Credit Officer",
    description: "Performs daily route collections, member KYC registrations, and loan applications.",
    isSystemRole: true,
    createdAt: "2026-01-01T00:00:00Z",
    permissions: [
      { module: "customers", actions: ["view", "create", "edit"] },
      { module: "loans", actions: ["view", "create"] },
      { module: "savings", actions: ["view", "create"] },
      { module: "collections", actions: ["view", "create"] },
      { module: "reports", actions: ["view"] },
    ],
  },
  {
    id: "role-cashier",
    name: "Branch Cashier & Accountant",
    description: "Counter deposits, voluntary savings withdrawals, and daily cash reconciliations.",
    isSystemRole: true,
    createdAt: "2026-01-01T00:00:00Z",
    permissions: [
      { module: "customers", actions: ["view"] },
      { module: "loans", actions: ["view"] },
      { module: "savings", actions: ["view", "create", "edit"] },
      { module: "collections", actions: ["view", "create"] },
      { module: "reports", actions: ["view", "export"] },
    ],
  },
  {
    id: "role-auditor",
    name: "Compliance & MRA Auditor",
    description: "Read-only access to all institutional ledgers, audit trails, and regulatory export reports.",
    isSystemRole: true,
    createdAt: "2026-01-01T00:00:00Z",
    permissions: [
      { module: "customers", actions: ["view"] },
      { module: "loans", actions: ["view"] },
      { module: "savings", actions: ["view"] },
      { module: "collections", actions: ["view"] },
      { module: "branches", actions: ["view"] },
      { module: "staff", actions: ["view"] },
      { module: "reports", actions: ["view", "export"] },
      { module: "settings", actions: ["view"] },
      { module: "audit", actions: ["view", "export"] },
    ],
  },
  {
    id: "role-customer",
    name: "Borrower Member",
    description: "Self-service viewing of active loans, weekly installment schedules, savings balance, and receipts.",
    isSystemRole: true,
    createdAt: "2026-01-01T00:00:00Z",
    permissions: [
      { module: "customers", actions: ["view"] },
      { module: "loans", actions: ["view"] },
      { module: "savings", actions: ["view"] },
      { module: "collections", actions: ["view"] },
    ],
  },
];

// ─── MODULE LABELS & ACTION METADATA ──────────────────────────
export const MODULE_METADATA: Record<
  SystemModule,
  { label: string; availableActions: PermissionAction[] }
> = {
  customers: {
    label: "Members & KYC",
    availableActions: ["view", "create", "edit", "delete"],
  },
  loans: {
    label: "Loan Portfolio",
    availableActions: ["view", "create", "edit", "delete", "approve"],
  },
  savings: {
    label: "Savings Vault",
    availableActions: ["view", "create", "edit", "delete"],
  },
  collections: {
    label: "Collections & Receipts",
    availableActions: ["view", "create", "edit", "delete", "reverse"],
  },
  branches: {
    label: "Branches",
    availableActions: ["view", "create", "edit", "delete"],
  },
  staff: {
    label: "Staff & Officers",
    availableActions: ["view", "create", "edit", "delete"],
  },
  reports: {
    label: "Reports & Analytics",
    availableActions: ["view", "export"],
  },
  settings: {
    label: "System Settings",
    availableActions: ["view", "edit"],
  },
  audit: {
    label: "Activity & Error Audit",
    availableActions: ["view", "export"],
  },
};

export const ACTION_LABELS: Record<PermissionAction, { label: string }> = {
  view: { label: "View" },
  create: { label: "Create" },
  edit: { label: "Edit" },
  delete: { label: "Delete" },
  approve: { label: "Approve" },
  export: { label: "Export" },
  reverse: { label: "Reverse" },
};
