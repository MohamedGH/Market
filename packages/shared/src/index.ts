export type UserRole = "vendor" | "consumer" | "organizer" | "admin";

export type Money = { amount: number; currency: "EUR" };

export type MarketSummary = {
  id: string;
  name: string;
  city: string;
  address: string;
  weekday?: string;
  vendorCount?: number;
};

export type ProductSummary = {
  id: string;
  vendorId: string;
  name: string;
  category: string;
  price: Money;
  unit: "piece" | "kg" | "100g" | "liter" | "lot";
  availableQuantity: number;
};

export type SyncMutation = {
  id: string;
  entity: "sale" | "stock-movement" | "loss";
  createdAt: string;
  payload: Record<string, unknown>;
};

export type ApiError = {
  message: string;
  code?: string;
  requestId?: string;
  errors?: Record<string, string[]>;
};
