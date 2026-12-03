import React, { useCallback, useEffect, useState } from "react";
import { api } from "@/lib/api";
import { useAuthStore } from "@/store";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { EmptyState, Skeleton } from "@/components/ui/empty-state";
import { ErrorState } from "@/components/ui/error-state";
import { toast } from "@/components/ui/toast-system";
import { Vault } from "@/lib/icons";

interface GlAccount {
  id: number;
  code: string;
  name: string;
  type: string;
  currency?: string;
  isPostable: boolean;
  isActive: boolean;
  children: GlAccount[];
}

const typeClass = (type: string) => ({
  asset: "bg-emerald-100 text-emerald-900",
  liability: "bg-rose-100 text-rose-900",
  equity: "bg-indigo-100 text-indigo-900",
  income: "bg-sky-100 text-sky-900",
  expense: "bg-amber-100 text-amber-900",
}[type] || "bg-slate-100 text-slate-700");

const flatten = (accounts: GlAccount[]): GlAccount[] =>
  accounts.flatMap((a) => [a, ...flatten(a.children || [])]);

const AccountRows: React.FC<{ accounts: GlAccount[]; depth: number }> = ({ accounts, depth }) => (
  <>
    {accounts.map((account) => (
      <React.Fragment key={account.id}>
        <tr className="border-b border-slate-100 dark:border-slate-800">
          <td className="py-2 pr-3 font-mono text-xs" style={{ paddingLeft: `${depth * 1.25 + 0.75}rem` }}>{account.code}</td>
          <td className="py-2 pr-3 text-sm font-medium">{account.name}</td>
          <td className="py-2 pr-3"><Badge className={`capitalize ${typeClass(account.type)}`}>{account.type}</Badge></td>
          <td className="py-2 pr-3 text-xs text-slate-500">{account.currency || "—"}</td>
          <td className="py-2 pr-3 text-xs">{account.isPostable ? "Postable" : "Header"}</td>
          <td className="py-2 text-xs">{account.isActive ? <span className="text-emerald-600">Active</span> : <span className="text-slate-400">Inactive</span>}</td>
        </tr>
        {account.children?.length > 0 && <AccountRows accounts={account.children} depth={depth + 1} />}
      </React.Fragment>
    ))}
  </>
);

export const ChartOfAccountsPage: React.FC = () => {
  const user = useAuthStore((state) => state.user);
  const [accounts, setAccounts] = useState<GlAccount[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [creating, setCreating] = useState(false);
  const [busy, setBusy] = useState(false);
  const [form, setForm] = useState({ code: "", name: "", type: "asset", parent_id: "", currency: "", is_postable: true });

  const refresh = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const result = await api.gl.accounts();
      setAccounts(result.data || []);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Chart of accounts unavailable.");
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => { void refresh(); }, [refresh]);

  const create = async () => {
    setBusy(true);
    try {
      await api.gl.createAccount({
        code: form.code,
        name: form.name,
        type: form.type,
        parent_id: form.parent_id ? Number(form.parent_id) : null,
        currency: form.currency || null,
        is_postable: form.is_postable,
      });
      toast.success("Account created.");
      setCreating(false);
      setForm({ code: "", name: "", type: "asset", parent_id: "", currency: "", is_postable: true });
      await refresh();
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Could not create account.");
    } finally {
      setBusy(false);
    }
  };

  if (error && !accounts.length) {
    return <div className="p-5 sm:p-6"><ErrorState title="Chart of accounts unavailable" message={error} errorCode="COA_UNAVAILABLE" onRetry={() => void refresh()} showFallbackToDemo={false} /></div>;
  }

  const flat = flatten(accounts);

  return (
    <div className="space-y-5 p-4 sm:p-6">
      <header className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-extrabold text-slate-900 dark:text-white">Chart of Accounts</h1>
          <p className="mt-1 max-w-2xl text-sm leading-6 text-slate-600 dark:text-slate-300">Tenant-scoped account hierarchy. Header accounts group children; only postable accounts accept journal lines.</p>
        </div>
        {user?.role === "admin" && <Button size="sm" onClick={() => setCreating(true)}>New account</Button>}
      </header>

      <Card className="rounded-2xl">
        <CardHeader><CardTitle className="flex items-center gap-2 text-base"><Vault className="h-4 w-4 text-[#6D6E75]" /> Accounts ({flat.length})</CardTitle></CardHeader>
        <CardContent>
          {loading && !accounts.length ? <div className="space-y-2">{[0, 1, 2].map((k) => <Skeleton key={k} className="h-10 rounded-lg" />)}</div> : accounts.length ? <div className="overflow-x-auto">
            <table className="w-full text-left">
              <thead><tr className="border-b border-slate-200 text-xs text-slate-500 dark:border-slate-700">
                <th className="py-2 pl-3 font-medium">Code</th><th className="py-2 font-medium">Name</th><th className="py-2 font-medium">Type</th><th className="py-2 font-medium">Currency</th><th className="py-2 font-medium">Posting</th><th className="py-2 font-medium">Status</th>
              </tr></thead>
              <tbody><AccountRows accounts={accounts} depth={0} /></tbody>
            </table>
          </div> : <EmptyState title="No accounts" description="The chart of accounts has not been provisioned for this organization." variant="general" />}
        </CardContent>
      </Card>

      <Dialog open={creating} onOpenChange={(open) => { if (!open) setCreating(false); }}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>New account</DialogTitle>
            <DialogDescription>Codes must be unique within the organization. Assign a parent to nest the account in the hierarchy.</DialogDescription>
          </DialogHeader>
          <div className="space-y-3">
            <label className="block text-xs font-medium text-slate-600">Code<input value={form.code} onChange={(e) => setForm({ ...form, code: e.target.value })} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
            <label className="block text-xs font-medium text-slate-600">Name<input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
            <div className="grid grid-cols-2 gap-3">
              <label className="block text-xs font-medium text-slate-600">Type
                <select value={form.type} onChange={(e) => setForm({ ...form, type: e.target.value })} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900">
                  {["asset", "liability", "equity", "income", "expense"].map((t) => <option key={t} value={t}>{t}</option>)}
                </select>
              </label>
              <label className="block text-xs font-medium text-slate-600">Currency (optional)<input value={form.currency} onChange={(e) => setForm({ ...form, currency: e.target.value })} placeholder="USD" className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
            </div>
            <label className="block text-xs font-medium text-slate-600">Parent account (optional)
              <select value={form.parent_id} onChange={(e) => setForm({ ...form, parent_id: e.target.value })} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900">
                <option value="">None — top level</option>
                {flat.map((a) => <option key={a.id} value={a.id}>{a.code} — {a.name}</option>)}
              </select>
            </label>
            <label className="flex items-center gap-2 text-xs font-medium text-slate-600"><input type="checkbox" checked={form.is_postable} onChange={(e) => setForm({ ...form, is_postable: e.target.checked })} /> Postable (accepts journal lines)</label>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setCreating(false)}>Cancel</Button>
            <Button disabled={busy || !form.code.trim() || !form.name.trim()} onClick={() => void create()}>Create</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
};
