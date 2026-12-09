import { ApiClientError } from '../../api/client';

interface ErrorBannerProps {
  readonly error: unknown;
  readonly fallbackTitle?: string;
}

function formatDetails(details: Record<string, unknown>): string | null {
  const keys = Object.keys(details);
  if (keys.length === 0) {
    return null;
  }
  try {
    return JSON.stringify(details, null, 2);
  } catch {
    return null;
  }
}

/**
 * Muestra de forma segura errores estándar JSON (/api/v1: error, status, message, details)
 * distinguiendo 401, 403, 422 y 429 con escape nativo JSX de React.
 */
export function ErrorBanner({ error, fallbackTitle }: ErrorBannerProps) {
  if (!error) {
    return null;
  }

  if (error instanceof ApiClientError) {
    const titlePrefix =
      error.status === 401
        ? 'HTTP 401 · Autenticación requerida'
        : error.status === 403
          ? 'HTTP 403 · Acceso denegado por RBAC'
          : error.status === 422
            ? 'HTTP 422 · Error de adaptación o validación'
            : error.status === 429
              ? 'HTTP 429 · Límite de intentos excedido'
              : error.status > 0
                ? `HTTP ${error.status}`
                : 'Error de conexión';

    const serializedDetails = formatDetails(error.details);

    return (
      <div className="alert-error" role="alert">
        <div>
          <strong>{titlePrefix}:</strong> {error.message}
        </div>
        {error.retryAfterSeconds !== undefined && (
          <div className="section-desc" style={{ color: '#7f1d1d', marginTop: '0.35rem' }}>
            Reintenta después de {error.retryAfterSeconds} segundos.
          </div>
        )}
        {serializedDetails !== null && (
          <details style={{ marginTop: '0.5rem' }}>
            <summary style={{ cursor: 'pointer', fontSize: '0.84rem', fontWeight: 600 }}>
              Ver detalles JSON del error
            </summary>
            <pre className="code-block">{serializedDetails}</pre>
          </details>
        )}
      </div>
    );
  }

  const message =
    error instanceof Error ? error.message : 'Ocurrió un error inesperado al procesar la solicitud.';

  return (
    <div className="alert-error" role="alert">
      <strong>{fallbackTitle ?? 'Error'}:</strong> {message}
    </div>
  );
}
