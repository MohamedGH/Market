import type { Product } from "../data";

export type DemoSale = {
  id: string;
  customer: string;
  product: string;
  amount: number;
  payment: string;
  time: string;
  status: string;
  productId?: string;
  quantity?: number;
  createdAt?: string;
};

export type DemoSaleInput = {
  productId: string;
  quantity: number;
  payment: string;
};

export function recordOfflineDemoSale(
  products: Product[],
  sales: DemoSale[],
  input: DemoSaleInput,
  occurredAt = new Date(),
): { products: Product[]; sales: DemoSale[] } {
  if (!Number.isFinite(input.quantity) || input.quantity <= 0) {
    throw new RangeError("La quantité doit être supérieure à zéro.");
  }

  const selected = products.find((product) => product.id === input.productId);
  if (!selected) throw new Error("Ce produit n'existe plus dans les fixtures locales.");
  if (selected.stock < input.quantity) {
    throw new RangeError(`Stock insuffisant : ${selected.stock} ${selected.unit} disponible(s).`);
  }

  const remaining = Math.round((selected.stock - input.quantity) * 1000) / 1000;
  const amount = Math.round(selected.price * input.quantity * 100) / 100;
  const time = occurredAt.toLocaleTimeString("fr-FR", { hour: "2-digit", minute: "2-digit" });
  const sale: DemoSale = {
    id: `LOC-${occurredAt.getTime().toString(36).toUpperCase()}`,
    customer: "Client comptoir",
    product: selected.name,
    amount,
    payment: input.payment,
    time,
    status: "Payée · locale",
    productId: selected.id,
    quantity: input.quantity,
    createdAt: occurredAt.toISOString(),
  };

  return {
    products: products.map((product) => product.id === selected.id
      ? {
          ...product,
          stock: remaining,
          sold: Math.round((product.sold + input.quantity) * 1000) / 1000,
          status: remaining === 0 ? "Épuisé" : remaining <= 9 ? "Stock faible" : "Disponible",
        }
      : product),
    sales: [sale, ...sales],
  };
}

export function applyOfflineDemoStockMovement(
  products: Product[],
  productId: string,
  movement: "receipt" | "issue",
  quantity: number,
): Product[] {
  if (!Number.isFinite(quantity) || quantity <= 0) {
    throw new RangeError("La quantité du mouvement doit être supérieure à zéro.");
  }

  const selected = products.find((product) => product.id === productId);
  if (!selected) throw new Error("Produit introuvable dans les fixtures locales.");
  const delta = movement === "receipt" ? quantity : -quantity;
  const nextStock = Math.round((selected.stock + delta) * 1000) / 1000;
  if (nextStock < 0) throw new RangeError("Ce mouvement rendrait le stock négatif.");

  return products.map((product) => product.id === productId
    ? {
        ...product,
        stock: nextStock,
        status: nextStock === 0 ? "Épuisé" : nextStock <= 9 ? "Stock faible" : "Disponible",
      }
    : product);
}
