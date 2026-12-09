import type { ApiErrorPayload } from './types';

export class ApiClientError extends Error {
  public readonly status: number;
  public readonly details: Record<string, unknown>;
  public readonly isNetworkError: boolean;
  public readonly retryAfterSeconds?: number;

  public constructor(
    message: string,
    status: number,
    details: Record<string, unknown> = {},
    isNetworkError = false,
    retryAfterSeconds?: number,
  ) {
    super(message);
    this.name = 'ApiClientError';
    this.status = status;
    this.details = details;
    this.isNetworkError = isNetworkError;
    this.retryAfterSeconds = retryAfterSeconds;
  }
}

export interface RequestOptions {
  readonly method?: 'GET' | 'POST' | 'PUT' | 'DELETE';
  readonly query?: Record<string, string | number | boolean | undefined>;
  readonly body?: unknown;
  readonly rawBody?: string;
  readonly contentType?: string;
  readonly accept?: string;
  readonly signal?: AbortSignal;
}

export interface BinaryDownloadResult {
  readonly blob: Blob;
  readonly contentType: string;
  readonly filename: string | null;
  readonly checksumSha256: string | null;
}

const API_BASE_URL = (import.meta.env.VITE_API_BASE_URL ?? '').replace(/\/+$/, '');

type UnauthorizedListener = () => void;
let unauthorizedListener: UnauthorizedListener | null = null;

export function registerUnauthorizedListener(listener: UnauthorizedListener | null): void {
  unauthorizedListener = listener;
}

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

function parseRetryAfter(headerValue: string | null): number | undefined {
  if (!headerValue) {
    return undefined;
  }
  const parsed = Number.parseInt(headerValue, 10);
  return Number.isFinite(parsed) && parsed > 0 ? parsed : undefined;
}

function parseFilename(contentDisposition: string | null): string | null {
  if (!contentDisposition) {
    return null;
  }
  const match = /filename="?([^";]+)"?/i.exec(contentDisposition);
  return match?.[1] ?? null;
}

async function performFetch(
  path: string,
  options: RequestOptions = {},
  defaultAccept = 'application/json',
): Promise<Response> {
  const url = buildUrl(path, options.query);
  const headers: Record<string, string> = {
    Accept: options.accept ?? defaultAccept,
  };

  let serializedBody: string | undefined;
  if (options.rawBody !== undefined) {
    headers['Content-Type'] = options.contentType ?? 'text/plain; charset=UTF-8';
    serializedBody = options.rawBody;
  } else if (options.body !== undefined) {
    headers['Content-Type'] = options.contentType ?? 'application/json';
    serializedBody = JSON.stringify(options.body);
  }

  try {
    return await fetch(url, {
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
}

function throwFromErrorResponse(
  response: Response,
  rawText: string,
  path: string,
): never {
  if (response.status === 401 && !path.endsWith('/auth/login') && !path.endsWith('/auth/me')) {
    unauthorizedListener?.();
  }

  const retryAfter = parseRetryAfter(response.headers.get('Retry-After'));
  if (rawText !== '') {
    try {
      const parsed: unknown = JSON.parse(rawText);
      if (isApiErrorPayload(parsed)) {
        throw new ApiClientError(
          parsed.message,
          parsed.status || response.status,
          parsed.details ?? {},
          false,
          retryAfter,
        );
      }
    } catch (err) {
      if (err instanceof ApiClientError) {
        throw err;
      }
    }
  }

  throw new ApiClientError(
    `Error HTTP ${response.status} al consultar ${path}.`,
    response.status,
    {},
    false,
    retryAfter,
  );
}

/**
 * Cliente HTTP tipado basado en fetch con credentials: 'include' para cookies HttpOnly.
 */
export async function apiRequest<T>(path: string, options: RequestOptions = {}): Promise<T> {
  const response = await performFetch(path, options, 'application/json');
  const rawText = await response.text();

  if (!response.ok) {
    throwFromErrorResponse(response, rawText, path);
  }

  if (rawText === '') {
    return null as T;
  }

  try {
    return JSON.parse(rawText) as T;
  } catch {
    throw new ApiClientError('La respuesta del servidor no contiene JSON válido.', response.status);
  }
}

/**
 * Ejecuta una petición esperando texto plano/XML/CSV/HTML con manejo uniforme de errores JSON.
 */
export async function apiRequestText(path: string, options: RequestOptions = {}): Promise<string> {
  const response = await performFetch(path, options, '*/*');
  const rawText = await response.text();

  if (!response.ok) {
    throwFromErrorResponse(response, rawText, path);
  }

  return rawText;
}

/**
 * Ejecuta una descarga binaria/textual autenticada preservando headers Content-Disposition y X-Checksum-Sha256.
 */
export async function apiDownload(
  path: string,
  options: RequestOptions = {},
): Promise<BinaryDownloadResult> {
  const response = await performFetch(path, options, '*/*');

  if (!response.ok) {
    const rawText = await response.text();
    throwFromErrorResponse(response, rawText, path);
  }

  const blob = await response.blob();
  return {
    blob,
    contentType: response.headers.get('Content-Type') ?? 'application/octet-stream',
    filename: parseFilename(response.headers.get('Content-Disposition')),
    checksumSha256: response.headers.get('X-Checksum-Sha256'),
  };
}

/**
 * Dispara la descarga en el navegador de forma segura mediante ObjectURL temporal.
 */
export function triggerBrowserDownload(blob: Blob, filename: string): void {
  const objectUrl = URL.createObjectURL(blob);
  const anchor = document.createElement('a');
  anchor.href = objectUrl;
  anchor.download = filename;
  anchor.rel = 'noopener noreferrer';
  document.body.appendChild(anchor);
  anchor.click();
  document.body.removeChild(anchor);
  window.setTimeout(() => URL.revokeObjectURL(objectUrl), 1000);
}
