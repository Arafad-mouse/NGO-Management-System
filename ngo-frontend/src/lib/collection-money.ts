export function toMinorUnits(amount: number | string | null | undefined): number {
  const value = Number(amount);
  return Number.isFinite(value) ? Math.round(value * 100) : 0;
}

export function fromMinorUnits(amount: number): number {
  return amount / 100;
}

export function remainingInstallmentMinorUnits(installment: {
  outstanding?: number | string | null;
  expected?: number | string | null;
  paid?: number | string | null;
}): number {
  if (installment.outstanding != null) {
    return Math.max(0, toMinorUnits(installment.outstanding));
  }
  return Math.max(0, toMinorUnits(installment.expected) - toMinorUnits(installment.paid));
}
