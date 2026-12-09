import type { ApiErrorPayload } from './types';

export class ApiClientError extends Error {
  public readonly status: number;
  public readonly details: Record<string, unknown>;
  public readonly isNetworkError: boolean;

  public constructor(
    message: string,
    status: number,
    details: Record<string, unknown> = {},
    isNetworkError = false,
  ) {
    super(message);
    this.name = 'ApiClientError';
    this.status = status;
    this.details = details;
    this.isNetworkError = isNetworkError;
  }
}

export interface RequestOptions {
  readonly method?: 'GET' | 'POST' | 'PUT' | 'DELETE';
  readonly query?: Record<string, string | number | boolean | undefined>;
  readonly body?: unknown;
  readonly signal?: AbortSignal;
}

const API_BASE_URL = (import.meta.env.VITE_API_BASE_URL ?? '').replace(/\/+$/, '');

function buildUrl(path: string, query?: RequestOptions['query']): string {
  const normalizedPath = path.startsWith('/') ? path : `/${path}`;
  const base = `${API_BASE_URL}${normalizedPath}`;

  if (!query) {
    return base;
  }

  const search = new URLSearchParams();
  for (const [key, value] of Object.entries(query)) {
    if (value !== undefined && value !== '') {
      search.set(key, String(value));
    }
  }

  const qs = search.toString();
  return qs !== '' ? `${base}?${qs}` : base;
}

function isApiErrorPayload(value: unknown): value is ApiErrorPayload {
  return (
    typeof value === 'object' &&
    value !== null &&
    'error' in value &&
    (value as Record<string, unknown>).error === true &&
    typeof (value as Record<string, unknown>).message === 'string'
  );
}

/**
 * Cliente HTTP tipado basado en fetch con credentials: 'include' para cookies HttpOnly.
 */
export async function apiRequest<T>(path: string, options: RequestOptions = {}): Promise<T> {
  const url = buildUrl(path, options.query);
  const headers: Record<string, string> = {
    Accept: 'application/json',
  };

  let serializedBody: string | undefined;
  if (options.body !== undefined) {
    headers['Content-Type'] = 'application/json';
    serializedBody = JSON.stringify(options.body);
  }

  let response: Response;
  try {
    response = await fetch(url, {
      method: options.method ?? 'GET',
      credentials: 'include',
      headers,
      body: serializedBody,
      signal: options.signal,
    });
  } catch (error) {
    const reason = error instanceof Error ? error.message : 'Fallo de red al contactar /api/v1';
    throw new ApiClientError(reason, 0, { cause: reason }, true);
  }

  const rawText = await response.text();
  let parsed: unknown = null;

  if (rawText !== '') {
    try {
      parsed = JSON.parse(rawText);
    } catch {
      if (!response.ok) {
        throw new ApiClientError(
          `Respuesta no JSON del servidor (HTTP ${response.status}).`,
          response.status,
        );
      }
      throw new ApiClientError('La respuesta del servidor no contiene JSON válido.', response.status);
    }
  }

  if (!response.ok) {
    if (isApiErrorPayload(parsed)) {
      throw new ApiClientError(parsed.message, parsed.status, parsed.details);
    }
    throw new ApiClientError(`Error HTTP ${response.status} al consultar ${path}.`, response.status);
  }

  return parsed as T;
}
