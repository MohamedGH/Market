import type { ApiError, MarketSummary } from "@marche-connect/shared";

const API_BASE_URL = (import.meta.env.VITE_API_URL ?? "http://127.0.0.1:8000/api").replace(/\/$/, "");

export class ApiRequestError extends Error {
  constructor(
    message: string,
    public readonly status: number,
    public readonly details?: ApiError,
  ) {
    super(message);
    this.name = "ApiRequestError";
  }
}

async function request<T>(path: string, init?: RequestInit): Promise<T> {
  const response = await fetch(`${API_BASE_URL}${path}`, {
    ...init,
    headers: {
      Accept: "application/json",
      ...(init?.body ? { "Content-Type": "application/json" } : {}),
      ...init?.headers,
    },
  });

  const payload: unknown = await response.json().catch(() => null);
  if (!response.ok) {
    const details = payload && typeof payload === "object" ? payload as ApiError : undefined;
    throw new ApiRequestError(details?.message ?? "Une erreur est survenue.", response.status, details);
  }
  return payload as T;
}

export function getMarkets(): Promise<{ data: MarketSummary[] }> {
  return request<{ data: MarketSummary[] }>("/markets");
}

export function getApiHealth(): Promise<{ status: string; application: string; timestamp: string }> {
  return request("/health");
}
