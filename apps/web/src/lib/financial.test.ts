import { describe, expect, it } from "vitest";
import { estimateOperatingResult, estimateStockAfterMovement } from "./financial";

describe("estimateOperatingResult", () => {
  it("soustrait les coûts et pertes du chiffre d'affaires", () => {
    expect(estimateOperatingResult({ revenue: 685, costOfGoods: 280, marketFees: 45, losses: 35, otherExpenses: 0 })).toBe(325);
  });

  it("refuse les montants négatifs", () => {
    expect(() => estimateOperatingResult({ revenue: -1, costOfGoods: 0, marketFees: 0, losses: 0, otherExpenses: 0 })).toThrow(RangeError);
  });
});

describe("estimateStockAfterMovement", () => {
  it("applique une entrée ou une sortie", () => {
    expect(estimateStockAfterMovement(8, -2.5)).toBe(5.5);
  });

  it("refuse un stock négatif", () => {
    expect(() => estimateStockAfterMovement(1, -2)).toThrow(RangeError);
  });
});
