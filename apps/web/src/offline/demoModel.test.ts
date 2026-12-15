import { describe, expect, it } from "vitest";
import { initialProducts, initialSales } from "../data";
import { applyOfflineDemoStockMovement, recordOfflineDemoSale } from "./demoModel";

describe("mode démonstration hors ligne", () => {
  it("enregistre une vente locale et débite immédiatement le stock", () => {
    const result = recordOfflineDemoSale(initialProducts, initialSales, {
      productId: "P-001",
      quantity: 2,
      payment: "Espèces",
    }, new Date("2026-12-15T08:30:00.000Z"));

    expect(result.sales[0]).toMatchObject({
      product: "Tomates anciennes",
      amount: 9,
      quantity: 2,
      status: "Payée · locale",
    });
    expect(result.sales[0].id).toMatch(/^LOC-/);
    expect(result.products.find((product) => product.id === "P-001")).toMatchObject({
      stock: 16,
      sold: 34,
      status: "Disponible",
    });
  });

  it("refuse une vente supérieure au stock disponible", () => {
    expect(() => recordOfflineDemoSale(initialProducts, initialSales, {
      productId: "P-002",
      quantity: 7,
      payment: "Espèces",
    })).toThrow(/Stock insuffisant/);
  });

  it("refuse une quantité nulle ou négative", () => {
    expect(() => recordOfflineDemoSale(initialProducts, initialSales, {
      productId: "P-001",
      quantity: 0,
      payment: "Espèces",
    })).toThrow(RangeError);
  });

  it("applique une réception locale au stock", () => {
    const updated = applyOfflineDemoStockMovement(initialProducts, "P-002", "receipt", 5);
    expect(updated.find((product) => product.id === "P-002")).toMatchObject({
      stock: 11,
      status: "Disponible",
    });
  });

  it("empêche une sortie qui rendrait le stock négatif", () => {
    expect(() => applyOfflineDemoStockMovement(initialProducts, "P-002", "issue", 7)).toThrow(/négatif/);
  });
});
