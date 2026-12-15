const configuredApiUrl = import.meta.env.VITE_API_URL?.trim();
const defaultApiUrl = import.meta.env.DEV ? "http://127.0.0.1:8000/api" : "";
const API_BASE_URL = (configuredApiUrl || defaultApiUrl).replace(/\/+$/, "");

export type ApiErrorPayload = {
  message?: string;
  errors?: Record<string, string[]>;
};

export class ApiError extends Error {
  constructor(message: string, public readonly status: number, public readonly fields?: Record<string, string[]>) {
    super(message);
    this.name = "ApiError";
  }
}

export async function apiRequest<T>(
  path: string,
  token?: string,
  init: RequestInit = {},
): Promise<T> {
  if (!API_BASE_URL) {
    throw new ApiError("L'API de Marché Connect n'est pas configurée. Définissez VITE_API_URL avec l'adresse HTTPS de l'API Laravel.", 0);
  }

  const headers = new Headers(init.headers);
  headers.set("Accept", "application/json");
  if (init.body && !headers.has("Content-Type")) headers.set("Content-Type", "application/json");
  if (token) headers.set("Authorization", "Bearer " + token);

  let response: Response;
  try {
    response = await fetch(API_BASE_URL + path, { ...init, headers });
  } catch {
    throw new ApiError("Impossible de joindre l'API. Vérifiez que Laravel est démarré et que VITE_API_URL est correct.", 0);
  }

  const payload = await response.json().catch(() => null) as ApiErrorPayload | null;
  if (!response.ok) {
    const fieldMessages = payload?.errors ? Object.values(payload.errors).flat() : [];
    throw new ApiError(fieldMessages[0] ?? payload?.message ?? "Une erreur est survenue.", response.status, payload?.errors);
  }

  return payload as T;
}