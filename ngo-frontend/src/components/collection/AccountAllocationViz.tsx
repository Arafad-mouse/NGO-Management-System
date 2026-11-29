import React from "react";
import { formatCurrency } from "@/lib/utils";
import { toMinorUnits, fromMinorUnits } from "@/lib/collection-money";
import { CheckCircle2, Landmark, PiggyBank } from "@/lib/icons";

interface AccountAllocationVizProps {
  contractReference: string;
  contractAmount: number;
  contractBalanceBefore: number;
  savingsAmount: number;
  savingsBalanceBefore: number;
  totalAmount: number;
}

export const AccountAllocationViz: React.FC<AccountAllocationVizProps> = ({
  contractReference,
  contractAmount,
  contractBalanceBefore,
  savingsAmount,
  savingsBalanceBefore,
  totalAmount,
}) => {
  const contractBalanceAfter = fromMinorUnits(
    Math.max(0, toMinorUnits(contractBalanceBefore) - toMinorUnits(contractAmount))
  );
  const savingsBalanceAfter = fromMinorUnits(
    toMinorUnits(savingsBalanceBefore) + toMinorUnits(savingsAmount)
  );

  return (
    <section className="space-y-3 rounded-2xl border border-[#AFB7FF] bg-[#F7F8FF] p-4 dark:bg-slate-900">
      <div className="text-center">
        <p className="text-[11px] font-bold uppercase tracking-wider text-slate-500">Allocation Preview</p>
        <p className="mt-1 text-2xl font-extrabold financial-value text-[#0C0D19] dark:text-white">
          {formatCurrency(totalAmount)}
        </p>
      </div>

      <div className={`grid gap-3 ${savingsAmount > 0 ? "sm:grid-cols-2" : "grid-cols-1"}`}>
        <div className="rounded-xl border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-950">
          <div className="flex items-center gap-2 text-xs font-bold text-slate-800 dark:text-slate-200">
            <span className="flex h-7 w-7 items-center justify-center rounded-lg bg-[#AFB7FF] text-[#0C0D19]"><Landmark className="h-4 w-4" /></span>
            <span className="min-w-0 truncate">Financing contract · {contractReference}</span>
          </div>
          <p className="mt-3 text-lg font-extrabold financial-value text-[#0C0D19] dark:text-white">{formatCurrency(contractAmount)}</p>
          <div className="mt-2 space-y-1 text-[11px] text-slate-500">
            <p>Outstanding before: {formatCurrency(contractBalanceBefore)}</p>
            <p className="font-semibold text-slate-800 dark:text-slate-200">Projected after: {formatCurrency(contractBalanceAfter)}</p>
          </div>
          <p className="mt-2 flex items-center gap-1 text-[10px] font-semibold text-slate-600 dark:text-slate-300">
            <CheckCircle2 className="h-3 w-3" /> Contract allocation
          </p>
        </div>

        {savingsAmount > 0 && (
          <div className="rounded-xl border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-950">
            <div className="flex items-center gap-2 text-xs font-bold text-slate-800 dark:text-slate-200">
              <span className="flex h-7 w-7 items-center justify-center rounded-lg bg-[#EBF9BB] text-[#0C0D19]"><PiggyBank className="h-4 w-4" /></span>
              <span>Optional savings deposit</span>
            </div>
            <p className="mt-3 text-lg font-extrabold financial-value text-[#0C0D19] dark:text-white">{formatCurrency(savingsAmount)}</p>
            <div className="mt-2 space-y-1 text-[11px] text-slate-500">
              <p>Balance before: {formatCurrency(savingsBalanceBefore)}</p>
              <p className="font-semibold text-slate-800 dark:text-slate-200">Projected after: {formatCurrency(savingsBalanceAfter)}</p>
            </div>
            <p className="mt-2 flex items-center gap-1 text-[10px] font-semibold text-slate-600 dark:text-slate-300">
              <CheckCircle2 className="h-3 w-3" /> Separate savings allocation
            </p>
          </div>
        )}
      </div>
    </section>
  );
};
