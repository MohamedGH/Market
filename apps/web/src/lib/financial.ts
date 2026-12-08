export type DailyCosts = {
  revenue: number;
  costOfGoods: number;
  marketFees: number;
  losses: number;
  otherExpenses: number;
};

export function estimateOperatingResult(costs: DailyCosts): number {
  const values = Object.values(costs);
  if (values.some((value) => !Number.isFinite(value) || value < 0)) {
    throw new RangeError("Les montants doivent être des nombres positifs ou nuls.");
  }
  return Math.round((costs.revenue - costs.costOfGoods - costs.marketFees - costs.losses - costs.otherExpenses) * 100) / 100;
}

export function estimateStockAfterMovement(current: number, delta: number): number {
  if (!Number.isFinite(current) || !Number.isFinite(delta) || current < 0) {
    throw new RangeError("Stock invalide.");
  }
  const next = Math.round((current + delta) * 1000) / 1000;
  if (next < 0) throw new RangeError("Le mouvement ferait passer le stock sous zéro.");
  return next;
}
