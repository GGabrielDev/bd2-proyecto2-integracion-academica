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
  CompetenciaEstadistica,
  EstadisticasCompetenciasResponse,
  HealthStatusResponse,
  LapsosResponse,
  RendimientoEvaluacionesResponse,
  SourcedResult,
} from './types';

interface BackendCompetenciaRow {
  readonly competencia: string;
  readonly total_calificaciones?: number;
  readonly total_evaluaciones?: number;
  readonly total_aprobadas?: number;
  readonly total_aprobados?: number;
  readonly tasa_aprobacion_pct?: number;
  readonly promedio_nota_uneg?: number | string | null;
  readonly promedio_nota_definitiva?: number | string | null;
  readonly promedio_porcentual?: number | string | null;
}

interface BackendCompetenciasResponse {
  readonly periodo?: string | null;
  readonly periodo_codigo?: string;
  readonly items: readonly BackendCompetenciaRow[];
}

function normalizeCompetencias(
  raw: BackendCompetenciasResponse,
  fallbackPeriodo: string,
): EstadisticasCompetenciasResponse {
  const items: CompetenciaEstadistica[] = raw.items.map((row) => {
    const total = Number(row.total_calificaciones ?? row.total_evaluaciones ?? 0);
    const aprobados = Number(row.total_aprobadas ?? row.total_aprobados ?? 0);
    const tasa =
      typeof row.tasa_aprobacion_pct === 'number'
        ? row.tasa_aprobacion_pct
        : total > 0
          ? Number(((aprobados / total) * 100).toFixed(2))
          : 0;
    const promedioNota = Number(
      row.promedio_nota_uneg ?? row.promedio_nota_definitiva ?? 0,
    );
    const promedioPct =
      row.promedio_porcentual !== undefined && row.promedio_porcentual !== null
        ? Number(row.promedio_porcentual)
        : promedioNota > 0
          ? Number((promedioNota * 10).toFixed(1))
          : 0;

    return {
      competencia: row.competencia,
      total_evaluaciones: total,
      total_aprobados: aprobados,
      tasa_aprobacion_pct: tasa,
      promedio_nota_definitiva: Number.isFinite(promedioNota) ? promedioNota : 0,
      promedio_porcentual: Number.isFinite(promedioPct) ? promedioPct : 0,
    };
  });

  return {
    periodo_codigo: raw.periodo_codigo ?? raw.periodo ?? fallbackPeriodo,
    items,
  };
}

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
    async () => {
      const raw = await apiRequest<BackendCompetenciasResponse>(
        '/api/v1/academico/estadisticas/competencias',
        {
          query: { periodo: periodoCodigo },
          signal,
        },
      );
      return normalizeCompetencias(raw, periodoCodigo);
    },
    () => getMockCompetencias(periodoCodigo),
    signal,
  );
}

export async function fetchRendimientoEvaluaciones(
  periodoCodigo: string,
  signal?: AbortSignal,
): Promise<SourcedResult<RendimientoEvaluacionesResponse>> {
  return withLocalFallback(
    async () => {
      const raw = await apiRequest<{
        readonly periodo?: string;
        readonly periodo_codigo?: string;
        readonly items: RendimientoEvaluacionesResponse['items'];
      }>('/api/v1/academico/estadisticas/rendimiento-evaluaciones', {
        query: { periodo: periodoCodigo },
        signal,
      });
      return {
        periodo_codigo: raw.periodo_codigo ?? raw.periodo ?? periodoCodigo,
        items: raw.items.map((item) => ({
          ...item,
          total_registros: Number(item.total_registros),
          promedio_porcentual_componente: Number(item.promedio_porcentual_componente),
        })),
      };
    },
    () => getMockRendimiento(periodoCodigo),
    signal,
  );
}
