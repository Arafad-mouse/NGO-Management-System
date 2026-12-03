import React, { useCallback, useEffect, useState } from "react";
import { api } from "@/lib/api";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { EmptyState, Skeleton } from "@/components/ui/empty-state";
import { ErrorState } from "@/components/ui/error-state";
import { toast } from "@/components/ui/toast-system";
import { Eye, FileText } from "@/lib/icons";

interface JournalLine {
  id: number;
  account_id: number;
  debit: string;
  credit: string;
  account?: { code: string; name: string };
}

interface JournalEntry {
  id: number;
  journal_number?: string;
  event?: string;
  entry_date?: string;
  memo?: string;
  status: string;
  currency?: string;
  rejection_reason?: string;
  lines?: JournalLine[];
}

interface AccountOption { id: number; code: string; name: string; isPostable: boolean; children?: AccountOption[] }

const statusClass = (status: string) => ({
  posted: "bg-emerald-100 text-emerald-900",
  reversed: "bg-slate-200 text-slate-700",
  submitted: "bg-indigo-100 text-indigo-900",
  draft: "bg-amber-100 text-amber-900",
}[status] || "bg-slate-100 text-slate-700");

const flatten = (accounts: AccountOption[]): AccountOption[] =>
  accounts.flatMap((a) => [a, ...flatten(a.children || [])]);

const money = (value?: string) => {
  const n = Number(value || 0);
  return n ? n.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : "—";
};

export const JournalEntriesPage: React.FC = () => {
  const [journals, setJournals] = useState<JournalEntry[]>([]);
  const [status, setStatus] = useState("");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [detail, setDetail] = useState<JournalEntry | null>(null);
  const [accounts, setAccounts] = useState<AccountOption[]>([]);
  const [action, setAction] = useState<{ kind: "approve" | "reject" | "reverse" | "submit"; journal: JournalEntry } | null>(null);
  const [reason, setReason] = useState("");
  const [busy, setBusy] = useState(false);
  const [creating, setCreating] = useState(false);
  const [draft, setDraft] = useState<{ memo: string; entry_date: string; lines: { account_id: string; debit: string; credit: string }[] }>({
    memo: "", entry_date: new Date().toISOString().slice(0, 10),
    lines: [
      { account_id: "", debit: "", credit: "0" },
      { account_id: "", debit: "0", credit: "" },
    ],
  });

  const refresh = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const result = await api.gl.journals({ status: status || undefined, from: from || undefined, to: to || undefined, per_page: 50 });
      setJournals(result.data || []);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Journal entries unavailable.");
    } finally {
      setLoading(false);
    }
  }, [status, from, to]);

  useEffect(() => { void refresh(); }, [refresh]);
  useEffect(() => { api.gl.accounts().then((r) => setAccounts(flatten((r.data || []) as AccountOption[]).filter((a) => a.isPostable))).catch(() => undefined); }, []);

  const openDetail = async (id: number) => {
    try {
      const result = await api.gl.journal(id);
      setDetail(result.data);
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Could not load journal.");
    }
  };

  const runAction = async () => {
    if (!action) return;
    setBusy(true);
    try {
      const id = action.journal.id;
      if (action.kind === "submit") await api.gl.submitJournal(id);
      if (action.kind === "approve") await api.gl.approveJournal(id);
      if (action.kind === "reject") await api.gl.rejectJournal(id, reason);
      if (action.kind === "reverse") await api.gl.reverseJournal(id, reason);
      toast.success(action.kind === "reverse" ? "Reversal requested; pending approval." : "Journal updated.");
      setAction(null);
      setReason("");
      setDetail(null);
      await refresh();
    } catch (reason_) {
      toast.error(reason_ instanceof Error ? reason_.message : "Action failed.");
    } finally {
      setBusy(false);
    }
  };

  const createDraft = async () => {
    setBusy(true);
    try {
      await api.gl.createJournal({
        memo: draft.memo || null,
        entry_date: draft.entry_date || null,
        lines: draft.lines.map((l) => ({ account_id: Number(l.account_id), debit: Number(l.debit || 0), credit: Number(l.credit || 0) })),
      });
      toast.success("Draft journal created. Submit it for checker approval.");
      setCreating(false);
      setStatus("draft");
      await refresh();
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "Could not create draft.");
    } finally {
      setBusy(false);
    }
  };

  const draftBalanced = (() => {
    const debits = draft.lines.reduce((sum, l) => sum + Number(l.debit || 0), 0);
    const credits = draft.lines.reduce((sum, l) => sum + Number(l.credit || 0), 0);
    return debits > 0 && debits === credits;
  })();
  const draftValid = draftBalanced && draft.lines.every((l) => l.account_id);

  if (error && !journals.length) {
    return <div className="p-5 sm:p-6"><ErrorState title="Journal entries unavailable" message={error} errorCode="JOURNALS_UNAVAILABLE" onRetry={() => void refresh()} showFallbackToDemo={false} /></div>;
  }

  return (
    <div className="space-y-5 p-4 sm:p-6">
      <header className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-extrabold text-slate-900 dark:text-white">Journal Entries</h1>
          <p className="mt-1 max-w-2xl text-sm leading-6 text-slate-600 dark:text-slate-300">Posted entries are immutable. Manual journals follow maker-checker: draft → submit → approve. Corrections use reversals, never edits.</p>
        </div>
        <Button size="sm" onClick={() => setCreating(true)}>New manual journal</Button>
      </header>

      <Card className="rounded-2xl">
        <CardHeader className="gap-4">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <CardTitle className="flex items-center gap-2 text-base"><FileText className="h-4 w-4 text-[#6D6E75]" /> Entries</CardTitle>
            <div className="flex flex-wrap items-center gap-2">
              {[{ v: "", l: "Posted history" }, { v: "draft", l: "Drafts" }, { v: "submitted", l: "Submitted" }, { v: "posted", l: "Posted" }, { v: "reversed", l: "Reversed" }].map((tab) => (
                <Button key={tab.v} size="sm" variant={status === tab.v ? "default" : "outline"} onClick={() => setStatus(tab.v)} className={status === tab.v ? "bg-[#0C0D19] text-white" : ""}>{tab.l}</Button>
              ))}
              <input aria-label="From date" type="date" value={from} onChange={(e) => setFrom(e.target.value)} className="h-9 rounded-lg border border-slate-200 bg-white px-2 text-sm dark:border-slate-700 dark:bg-slate-900" />
              <input aria-label="To date" type="date" value={to} onChange={(e) => setTo(e.target.value)} className="h-9 rounded-lg border border-slate-200 bg-white px-2 text-sm dark:border-slate-700 dark:bg-slate-900" />
            </div>
          </div>
        </CardHeader>
        <CardContent>
          {loading && !journals.length ? <div className="space-y-2">{[0, 1, 2].map((k) => <Skeleton key={k} className="h-12 rounded-lg" />)}</div> : journals.length ? <div className="overflow-x-auto">
            <table className="w-full text-left">
              <thead><tr className="border-b border-slate-200 text-xs text-slate-500 dark:border-slate-700">
                <th className="py-2 pl-2 font-medium">Journal</th><th className="py-2 font-medium">Date</th><th className="py-2 font-medium">Event</th><th className="py-2 font-medium">Memo</th><th className="py-2 font-medium">Status</th><th className="py-2 font-medium" />
              </tr></thead>
              <tbody>
                {journals.map((journal) => <tr key={journal.id} className="border-b border-slate-100 dark:border-slate-800">
                  <td className="py-2 pl-2 font-mono text-xs">{journal.journal_number || `#${journal.id}`}</td>
                  <td className="py-2 text-xs">{journal.entry_date ? new Date(journal.entry_date).toLocaleDateString() : "—"}</td>
                  <td className="py-2 text-xs">{journal.event || "manual"}</td>
                  <td className="max-w-56 truncate py-2 text-sm">{journal.memo || "—"}</td>
                  <td className="py-2"><Badge className={`capitalize ${statusClass(journal.status)}`}>{journal.status}</Badge></td>
                  <td className="py-2 pr-2 text-right"><Button variant="outline" size="sm" onClick={() => void openDetail(journal.id)}><Eye className="mr-1 h-4 w-4" /> View</Button></td>
                </tr>)}
              </tbody>
            </table>
          </div> : <EmptyState title="No journal entries" description="No entries match the current filter." variant="general" />}
        </CardContent>
      </Card>

      {/* Detail + lifecycle actions */}
      <Dialog open={!!detail} onOpenChange={(open) => { if (!open) setDetail(null); }}>
        <DialogContent className="max-w-2xl">
          <DialogHeader>
            <DialogTitle>{detail?.journal_number || `Journal #${detail?.id}`}</DialogTitle>
            <DialogDescription>{detail?.memo || detail?.event || "Manual journal"}{detail?.rejection_reason ? ` — rejected: ${detail.rejection_reason}` : ""}</DialogDescription>
          </DialogHeader>
          {detail && <>
            <table className="w-full text-left">
              <thead><tr className="border-b border-slate-200 text-xs text-slate-500 dark:border-slate-700">
                <th className="py-1 font-medium">Account</th><th className="py-1 text-right font-medium">Debit</th><th className="py-1 text-right font-medium">Credit</th>
              </tr></thead>
              <tbody>
                {(detail.lines || []).map((line) => <tr key={line.id} className="border-b border-slate-100 dark:border-slate-800">
                  <td className="py-1.5 text-sm"><span className="font-mono text-xs">{line.account?.code}</span> {line.account?.name}</td>
                  <td className="py-1.5 text-right font-mono text-sm">{money(line.debit)}</td>
                  <td className="py-1.5 text-right font-mono text-sm">{money(line.credit)}</td>
                </tr>)}
              </tbody>
            </table>
            <div className="flex flex-wrap justify-end gap-2">
              {detail.status === "draft" && <Button size="sm" onClick={() => setAction({ kind: "submit", journal: detail })}>Submit for approval</Button>}
              {detail.status === "submitted" && <>
                <Button size="sm" onClick={() => setAction({ kind: "approve", journal: detail })}>Approve and post</Button>
                <Button size="sm" variant="outline" className="text-rose-600" onClick={() => setAction({ kind: "reject", journal: detail })}>Reject</Button>
              </>}
              {detail.status === "posted" && <Button size="sm" variant="outline" onClick={() => setAction({ kind: "reverse", journal: detail })}>Request reversal</Button>}
            </div>
          </>}
        </DialogContent>
      </Dialog>

      {/* Action confirmation */}
      <Dialog open={!!action} onOpenChange={(open) => { if (!open) setAction(null); }}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{{ submit: "Submit journal", approve: "Approve and post", reject: "Reject journal", reverse: "Request reversal" }[action?.kind || "submit"]}</DialogTitle>
            <DialogDescription>
              {action?.kind === "approve" && "The checker must differ from the submitter; the backend enforces this. Posting is final — corrections use reversals."}
              {action?.kind === "reject" && "The journal returns to draft. A reason is required."}
              {action?.kind === "reverse" && "A reversal request is created for a second reviewer. A reason is required."}
              {action?.kind === "submit" && "A different designated checker must approve before this journal posts."}
            </DialogDescription>
          </DialogHeader>
          {(action?.kind === "reject" || action?.kind === "reverse") && (
            <label className="text-xs font-medium text-slate-600">Reason (required)
              <textarea rows={3} value={reason} onChange={(e) => setReason(e.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900" />
            </label>
          )}
          <DialogFooter>
            <Button variant="outline" onClick={() => setAction(null)}>Cancel</Button>
            <Button disabled={busy || ((action?.kind === "reject" || action?.kind === "reverse") && !reason.trim())} onClick={() => void runAction()}>Confirm</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* New manual journal */}
      <Dialog open={creating} onOpenChange={(open) => { if (!open) setCreating(false); }}>
        <DialogContent className="max-w-2xl">
          <DialogHeader>
            <DialogTitle>New manual journal</DialogTitle>
            <DialogDescription>Creates a draft — nothing posts until a different checker approves. Debits must equal credits.</DialogDescription>
          </DialogHeader>
          <div className="space-y-3">
            <div className="grid grid-cols-2 gap-3">
              <label className="block text-xs font-medium text-slate-600">Entry date<input type="date" value={draft.entry_date} onChange={(e) => setDraft({ ...draft, entry_date: e.target.value })} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
              <label className="block text-xs font-medium text-slate-600">Memo<input value={draft.memo} onChange={(e) => setDraft({ ...draft, memo: e.target.value })} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
            </div>
            {draft.lines.map((line, index) => <div key={index} className="grid grid-cols-[1fr_7rem_7rem_2rem] items-end gap-2">
              <label className="block text-xs font-medium text-slate-600">Account
                <select value={line.account_id} onChange={(e) => setDraft({ ...draft, lines: draft.lines.map((l, i) => i === index ? { ...l, account_id: e.target.value } : l) })} className="mt-1 w-full rounded-lg border border-slate-200 px-2 py-2 text-sm dark:border-slate-700 dark:bg-slate-900">
                  <option value="">Select…</option>
                  {accounts.map((a) => <option key={a.id} value={a.id}>{a.code} — {a.name}</option>)}
                </select>
              </label>
              <label className="block text-xs font-medium text-slate-600">Debit<input inputMode="decimal" value={line.debit} onChange={(e) => setDraft({ ...draft, lines: draft.lines.map((l, i) => i === index ? { ...l, debit: e.target.value } : l) })} className="mt-1 w-full rounded-lg border border-slate-200 px-2 py-2 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
              <label className="block text-xs font-medium text-slate-600">Credit<input inputMode="decimal" value={line.credit} onChange={(e) => setDraft({ ...draft, lines: draft.lines.map((l, i) => i === index ? { ...l, credit: e.target.value } : l) })} className="mt-1 w-full rounded-lg border border-slate-200 px-2 py-2 text-sm dark:border-slate-700 dark:bg-slate-900" /></label>
              <Button variant="outline" size="sm" disabled={draft.lines.length <= 2} onClick={() => setDraft({ ...draft, lines: draft.lines.filter((_, i) => i !== index) })}>×</Button>
            </div>)}
            <div className="flex items-center justify-between">
              <Button variant="outline" size="sm" onClick={() => setDraft({ ...draft, lines: [...draft.lines, { account_id: "", debit: "0", credit: "0" }] })}>Add line</Button>
              <p className={`text-xs font-medium ${draftBalanced ? "text-emerald-600" : "text-amber-600"}`}>{draftBalanced ? "Balanced" : "Debits must equal credits"}</p>
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setCreating(false)}>Cancel</Button>
            <Button disabled={busy || !draftValid} onClick={() => void createDraft()}>Create draft</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
};
