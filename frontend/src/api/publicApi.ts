import { apiRequest, ApiClientError } from './client';
import {
  getMockCompetencias,
  getMockRendimiento,
  MOCK_HEALTH,
  MOCK_LAPSOS,
  queryMockUnidades,
} from './mockData';
import type {
  CatalogoUnidadesQuery,
  CatalogoUnidadesResponse,
  EstadisticasCompetenciasResponse,
  HealthStatusResponse,
  LapsosResponse,
  RendimientoEvaluacionesResponse,
  SourcedResult,
} from './types';

/**
 * Ejecuta una petición pública tipada contra /api/v1 y hace fallback explícito
 * a datos mock locales cuando el endpoint público aún no está conectado (404/502/red).
 */
async function withLocalFallback<T>(
  loader: () => Promise<T>,
  fallback: () => T,
  signal?: AbortSignal,
): Promise<SourcedResult<T>> {
  try {
    const data = await loader();
    return { data, origin: 'api' };
  } catch (error) {
    if (signal?.aborted) {
      throw error;
    }

    const shouldFallback =
      error instanceof ApiClientError &&
      (error.isNetworkError || error.status === 404 || error.status === 502 || error.status === 503);

    if (!shouldFallback) {
      throw error;
    }

    return {
      data: fallback(),
      origin: 'mock',
      fallbackReason: error.message,
    };
  }
}

export async function fetchHealthStatus(signal?: AbortSignal): Promise<SourcedResult<HealthStatusResponse>> {
  return withLocalFallback(
    () => apiRequest<HealthStatusResponse>('/api/v1/health', { signal }),
    () => MOCK_HEALTH,
    signal,
  );
}

export async function fetchLapsos(signal?: AbortSignal): Promise<SourcedResult<LapsosResponse>> {
  return withLocalFallback(
    () => apiRequest<LapsosResponse>('/api/v1/academico/catalogo/lapsos', { signal }),
    () => ({ items: MOCK_LAPSOS }),
    signal,
  );
}

export async function fetchUnidadesCurriculares(
  params: CatalogoUnidadesQuery,
  signal?: AbortSignal,
): Promise<SourcedResult<CatalogoUnidadesResponse>> {
  return withLocalFallback(
    () =>
      apiRequest<CatalogoUnidadesResponse>('/api/v1/academico/catalogo/unidades-curriculares', {
        query: {
          q: params.q?.trim(),
          tipo_unidad: params.tipo_unidad === 'todos' ? undefined : params.tipo_unidad,
          limit: params.limit,
          offset: params.offset,
        },
        signal,
      }),
    () => queryMockUnidades(params),
    signal,
  );
}

export async function fetchEstadisticasCompetencias(
  periodoCodigo: string,
  signal?: AbortSignal,
): Promise<SourcedResult<EstadisticasCompetenciasResponse>> {
  return withLocalFallback(
    () =>
      apiRequest<EstadisticasCompetenciasResponse>('/api/v1/academico/estadisticas/competencias', {
        query: { periodo_codigo: periodoCodigo },
        signal,
      }),
    () => getMockCompetencias(periodoCodigo),
    signal,
  );
}

export async function fetchRendimientoEvaluaciones(
  periodoCodigo: string,
  signal?: AbortSignal,
): Promise<SourcedResult<RendimientoEvaluacionesResponse>> {
  return withLocalFallback(
    () =>
      apiRequest<RendimientoEvaluacionesResponse>(
        '/api/v1/academico/estadisticas/rendimiento-evaluaciones',
        {
          query: { periodo_codigo: periodoCodigo },
          signal,
        },
      ),
    () => getMockRendimiento(periodoCodigo),
    signal,
  );
}
