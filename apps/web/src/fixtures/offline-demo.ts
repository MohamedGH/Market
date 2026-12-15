import { initialProducts, initialSales } from "../data";
import type { DemoSale } from "../offline/demoModel";

export const OFFLINE_DEMO_FIXTURES = {
  products: initialProducts.map((product) => ({ ...product })),
  sales: initialSales.map((sale) => ({ ...sale })) as DemoSale[],
};
