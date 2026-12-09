/**
 * Tipos estrictos alineados con el contrato REST /api/v1 (docs/02 y docs/05)
 * y el Lenguaje Ubicuo UNEG (GLOSSARY.md).
 */

export type TipoUnidadCurricular =
  | 'regular'
  | 'taller_desarrollo_humano'
  | 'proyecto_investigacion';

export type TipoLapsoAcademico =
  | 'semestre_regular'
  | 'civa_intensivo'
  | 'trimestre_postgrado'
  | 'modular_postgrado';

export type MomentoEvaluativo = 'inicial' | 'procesos' | 'integrador';

export type RolUsuario = 'admin' | 'operador_integracion' | 'consulta';

export interface ApiErrorPayload {
  readonly error: true;
  readonly status: number;
  readonly message: string;
  readonly details: Record<string, unknown>;
}

export interface HealthCheckItem {
  readonly status: 'ok' | 'unavailable' | 'not_configured';
}

export interface HealthStatusResponse {
  readonly status: 'ok' | 'degraded';
  readonly service: string;
  readonly timestamp: string;
  readonly checks: {
    readonly api: HealthCheckItem;
    readonly database: HealthCheckItem;
    readonly storage: HealthCheckItem;
  };
}

export interface UnidadCurricularItem {
  readonly asignatura_codigo: string;
  readonly asignatura_nombre: string;
  readonly descripcion?: string | null;
  readonly tipo_unidad: TipoUnidadCurricular;
  readonly creditos: number;
  readonly area_conocimiento: string;
  readonly departamento: string;
  readonly relevancia?: number | null;
}

export interface CatalogoUnidadesQuery {
  readonly q?: string;
  readonly tipo_unidad?: TipoUnidadCurricular | 'todos';
  readonly limit?: number;
  readonly offset?: number;
}

export interface CatalogoUnidadesResponse {
  readonly items: readonly UnidadCurricularItem[];
  readonly total: number;
  readonly query: string;
}

export interface LapsoAcademico {
  readonly codigo: string;
  readonly nombre: string;
  readonly tipo_lapso: TipoLapsoAcademico;
  readonly fecha_inicio: string;
  readonly fecha_fin: string;
  readonly activo: boolean;
}

export interface LapsosResponse {
  readonly items: readonly LapsoAcademico[];
}

export interface CompetenciaEstadistica {
  readonly competencia: string;
  readonly total_evaluaciones: number;
  readonly total_aprobados: number;
  readonly tasa_aprobacion_pct: number;
  readonly promedio_nota_definitiva: number;
  readonly promedio_porcentual: number;
}

export interface EstadisticasCompetenciasResponse {
  readonly periodo_codigo: string;
  readonly items: readonly CompetenciaEstadistica[];
}

export interface RendimientoEvaluacionItem {
  readonly asignatura_codigo: string;
  readonly asignatura_nombre: string;
  readonly momento: MomentoEvaluativo;
  readonly tipo_evaluacion: string;
  readonly total_registros: number;
  readonly promedio_porcentual_componente: number;
}

export interface RendimientoEvaluacionesResponse {
  readonly periodo_codigo: string;
  readonly items: readonly RendimientoEvaluacionItem[];
}

/**
 * Metadato de origen de datos para distinguir respuestas en vivo de /api/v1
 * frente al modo de respaldo local mientras la API termina de conectarse.
 */
export type DataOrigin = 'api' | 'mock';

export interface SourcedResult<T> {
  readonly data: T;
  readonly origin: DataOrigin;
  readonly fallbackReason?: string;
}

/**
 * Contrato de sesión autenticada reservado para Issue #13 (no invocado en vistas públicas).
 */
export interface AuthenticatedUserProfile {
  readonly id: number;
  readonly nombre: string;
  readonly email: string;
  readonly rol: RolUsuario;
}
