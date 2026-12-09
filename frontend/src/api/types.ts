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

export type EstatusCace =
  | 'activo'
  | 'inactivo'
  | 'no_inscrito'
  | 'regimen_condicional'
  | 'retiro_temporal'
  | 'suspension_temporal'
  | 'retiro_definitivo'
  | 'suspension_definitiva'
  | 'egresado'
  | 'expulsado';

export type TipoBeneficioBseuneg =
  | 'beca_basica'
  | 'beca_residencia'
  | 'beca_excelencia'
  | 'ayudantia_formacion_integral'
  | 'ayudantia_basica_profesional'
  | 'ayudantia_deportiva'
  | 'ayudantia_cultural'
  | 'preparador'
  | 'estudiante_asesor';

export type ModalidadEvaluacion =
  | 'presencial'
  | 'tutorial'
  | 'distancia'
  | 'extraordinaria';

export type TipoResultado = 'numerica' | 'OB' | 'NP' | 'A' | 'NA';

export type EstadoAprobacion =
  | 'aprobado'
  | 'reprobado'
  | 'observacion_ob'
  | 'no_presento'
  | 'en_curso';

export type FuenteExternaCodigo =
  | 'ext_admision'
  | 'ext_bienestar'
  | 'ext_registro'
  | 'ext_lms';

export type EstadoEventoIngesta =
  | 'integrado'
  | 'advertencia_adaptacion'
  | 'error_adaptacion'
  | 'dependencia_faltante'
  | 'omitido_precedencia';

export type DriverAlmacenamiento = 'local_mount' | 's3_compatible' | 'remote_http';

export type DominioAutoritativo =
  | 'estudiantes'
  | 'beneficios_estudiantiles'
  | 'inscripciones'
  | 'calificaciones';

export type TipoReporteArchivado =
  | 'kardex'
  | 'rendimiento_asignatura'
  | 'auditoria_ingesta'
  | 'acta_xml';

export type FormatoReporte = 'json' | 'xml' | 'csv' | 'html';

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
  readonly query?: string;
}

export interface LapsoAcademico {
  readonly codigo: string;
  readonly nombre: string;
  readonly tipo_lapso: TipoLapsoAcademico;
  readonly fecha_inicio: string;
  readonly fecha_fin: string;
  readonly activo: boolean | number;
}

export interface LapsosResponse {
  readonly items: readonly LapsoAcademico[];
  readonly total?: number;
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

/* ============================================================================
 * Auth & RBAC
 * ============================================================================ */

export interface AuthenticatedUserProfile {
  readonly id: number;
  readonly nombre: string;
  readonly email: string;
  readonly rol: RolUsuario;
}

export interface LoginRequest {
  readonly email: string;
  readonly password: string;
}

export interface AuthSessionResponse {
  readonly authenticated: boolean;
  readonly user: AuthenticatedUserProfile;
}

export interface LogoutResponse {
  readonly authenticated: false;
}

/* ============================================================================
 * Academic Protected: Kardex UNEG, Historial, Nominal Queries & Export
 * ============================================================================ */

export interface KardexEstudiante {
  readonly cedula: string;
  readonly nombre_completo: string;
  readonly sede: string;
  readonly proyecto_carrera: string;
  readonly nivel_estudio: string;
  readonly tipo_alumno: string;
  readonly cohorte: number;
  readonly estado_academico: EstatusCace | string;
  readonly beneficio_socioeconomico_tipo: string | null;
}

export interface KardexResumen {
  readonly unidades_cursadas: number;
  readonly unidades_aprobadas: number;
  readonly creditos_cursados: number;
  readonly creditos_aprobados: number;
  readonly indice_academico_art34: number | null;
  readonly mencion_proyectada: string | null;
}

export interface KardexRegistro {
  readonly lapso: string;
  readonly tipo_lapso: string;
  readonly asignatura_codigo: string;
  readonly asignatura_nombre: string;
  readonly tipo_unidad: TipoUnidadCurricular | string;
  readonly creditos: number;
  readonly seccion: string;
  readonly intento_numero: number;
  readonly nota_definitiva: number | null;
  readonly nota_porcentual: number | null;
  readonly tipo_resultado: TipoResultado | string;
  readonly estado_aprobacion: EstadoAprobacion | string;
  readonly porcentaje_asistencia: number | null;
  readonly version_calificacion: number;
  readonly competencias: readonly string[];
  readonly alertas_reglamentarias?: readonly string[];
  readonly calificacion_id?: number | null;
}

export interface KardexResponse {
  readonly schema_version: string;
  readonly generado_en: string;
  readonly estudiante: KardexEstudiante;
  readonly resumen: KardexResumen;
  readonly historial_academico: readonly KardexRegistro[];
}

export interface CalificacionHistorialItem {
  readonly id: number;
  readonly calificacion_id: number;
  readonly version_numero: number;
  readonly nota_anterior: number | null;
  readonly tipo_resultado_anterior: string | null;
  readonly nota_nueva: number | null;
  readonly tipo_resultado_nueva: string | null;
  readonly detalle_anterior_json?: unknown;
  readonly motivo: string | null;
  readonly evento_id: number | null;
  readonly registrado_en: string;
}

export interface CalificacionHistorialResponse {
  readonly calificacion_id: number;
  readonly total: number;
  readonly items: readonly CalificacionHistorialItem[];
}

export interface BeneficioEstudianteItem {
  readonly cedula: string;
  readonly nombres: string;
  readonly apellidos: string;
  readonly sede: string;
  readonly proyecto_carrera: string;
  readonly estado_academico: string;
  readonly tipo_beneficio: string;
  readonly lapso_vigencia: string | null;
  readonly porcentaje_cobertura: number | string | null;
  readonly horas_semanales: number | string | null;
}

export interface ConsultaBeneficiosResponse {
  readonly tipo_beneficio: string;
  readonly total: number;
  readonly items: readonly BeneficioEstudianteItem[];
}

export interface CompetenciaCalificacionItem {
  readonly cedula: string;
  readonly asignatura_codigo: string;
  readonly asignatura_nombre: string;
  readonly periodo: string;
  readonly nota_definitiva: number | null;
  readonly nota_porcentual: number | string | null;
  readonly tipo_resultado: string;
  readonly estado_aprobacion: string;
  readonly modalidad: string;
  readonly competencias: string | readonly string[];
}

export interface ConsultaCompetenciasResponse {
  readonly periodo: string;
  readonly competencia: string;
  readonly total: number;
  readonly items: readonly CompetenciaCalificacionItem[];
}

export type ExportActaFormat = 'json' | 'xml' | 'csv';

/* ============================================================================
 * Integration, Mock Config, XML Import & Archived Reports
 * ============================================================================ */

export interface MockConfigState {
  readonly simular_cambio_atributo: boolean;
  readonly incluir_rotos: boolean;
  readonly updated_at: string;
}

export interface MockConfigUpdateRequest {
  readonly simular_cambio_atributo?: boolean;
  readonly incluir_rotos?: boolean;
}

export interface SyncSourceRequest {
  readonly fuente: FuenteExternaCodigo;
  readonly version?: 'v1' | 'v2' | 'xml';
  readonly format?: 'json' | 'xml';
  readonly simular_cambio_atributo?: boolean;
  readonly incluir_rotos?: boolean;
}

export interface SyncBatchResult {
  readonly sistema_fuente: string;
  readonly lote_id?: number;
  readonly lote_uuid?: string;
  readonly estado_lote: string;
  readonly total_recibidos?: number;
  readonly total_integrados?: number;
  readonly total_advertencias?: number;
  readonly total_errores?: number;
  readonly error?: string;
  readonly details?: Record<string, unknown>;
}

export interface SyncAllResponse {
  readonly order: readonly string[];
  readonly overall_status: 'completado' | 'parcial_con_errores' | 'fallido' | string;
  readonly sources: Record<string, SyncBatchResult>;
}

export interface IngestaLoteItem {
  readonly id: number;
  readonly uuid_lote: string;
  readonly sistema_fuente: string;
  readonly version_contrato: string;
  readonly estado_lote: string;
  readonly total_recibidos: number;
  readonly total_integrados: number;
  readonly total_advertencias: number;
  readonly total_errores: number;
  readonly snapshot_storage_key: string | null;
  readonly snapshot_sha256: string | null;
  readonly iniciado_en: string;
  readonly finalizado_en: string | null;
}

export interface IngestaLotesResponse {
  readonly total: number;
  readonly limit: number;
  readonly offset: number;
  readonly items: readonly IngestaLoteItem[];
}

export interface IngestaEventoItem {
  readonly id: number;
  readonly lote_id: number;
  readonly entidad_tipo: string;
  readonly clave_natural: string;
  readonly version_contrato: string;
  readonly estado: EstadoEventoIngesta | string;
  readonly motivo_error: string | null;
  readonly checksum_payload_sha256: string | null;
  readonly payload_raw_json: unknown;
  readonly errores_json: unknown;
  readonly creado_en: string;
}

export interface IngestaEventosResponse {
  readonly total: number;
  readonly limit: number;
  readonly offset: number;
  readonly items: readonly IngestaEventoItem[];
}

export interface ReporteOperativoItem {
  readonly sistema_fuente: string;
  readonly version_contrato: string;
  readonly estado: string;
  readonly motivo_error: string | null;
  readonly total_eventos: number;
  readonly ultimo_evento: string;
}

export interface ReporteOperativoResponse {
  readonly total: number;
  readonly items: readonly ReporteOperativoItem[];
}

export interface ImportActaXmlResponse {
  readonly formato_origen: string;
  readonly lote_id: number;
  readonly lote_uuid: string;
  readonly estado_lote: string;
  readonly total_recibidos: number;
  readonly total_integrados: number;
  readonly total_advertencias: number;
  readonly total_errores: number;
}

export interface ReporteArchivadoItem {
  readonly id: number;
  readonly uuid_reporte: string;
  readonly tipo_reporte: TipoReporteArchivado | string;
  readonly formato: FormatoReporte | string;
  readonly almacenamiento_id: number;
  readonly storage_key: string;
  readonly mime_type: string;
  readonly tamano_bytes: number;
  readonly checksum_sha256: string;
  readonly parametros_json: unknown;
  readonly generado_por: number | null;
  readonly creado_en: string;
}

export interface ReportesArchivadosResponse {
  readonly total: number;
  readonly items: readonly ReporteArchivadoItem[];
}

export interface ArchiveReportRequest {
  readonly tipo_reporte: TipoReporteArchivado;
  readonly formato: FormatoReporte;
  readonly parametros: Record<string, string>;
}

export interface ArchiveReportResponse {
  readonly id: number;
  readonly uuid_reporte: string;
  readonly tipo_reporte: string;
  readonly formato: string;
  readonly almacenamiento_id: number;
  readonly storage_key: string;
  readonly mime_type: string;
  readonly tamano_bytes: number;
  readonly checksum_sha256: string;
}

/* ============================================================================
 * Admin RBAC
 * ============================================================================ */

export interface SistemaFuenteItem {
  readonly id: number;
  readonly codigo: string;
  readonly nombre: string;
  readonly dominio_autoritativo: DominioAutoritativo | string;
  readonly version_activa: string;
  readonly endpoint_base: string;
  readonly config_json: string | Record<string, unknown>;
  readonly prioridad_precedencia: number;
  readonly activo: number | boolean;
}

export interface UpsertSistemaFuenteRequest {
  readonly codigo: string;
  readonly nombre: string;
  readonly dominio_autoritativo: DominioAutoritativo;
  readonly version_activa: string;
  readonly endpoint_base: string;
  readonly config_json: Record<string, unknown>;
  readonly prioridad_precedencia: number;
  readonly activo: boolean;
}

export interface AlmacenamientoItem {
  readonly id: number;
  readonly codigo: string;
  readonly nombre: string;
  readonly driver: DriverAlmacenamiento | string;
  readonly base_uri: string;
  readonly config_json: string | Record<string, unknown>;
  readonly es_predeterminado: number | boolean;
  readonly activo: number | boolean;
  readonly creado_en: string;
}

export interface UpsertAlmacenamientoRequest {
  readonly codigo: string;
  readonly nombre: string;
  readonly driver: DriverAlmacenamiento;
  readonly base_uri: string;
  readonly config_json: Record<string, unknown>;
  readonly es_predeterminado: boolean;
  readonly activo: boolean;
}

export interface UsuarioAdminItem {
  readonly id: number;
  readonly nombre: string;
  readonly email: string;
  readonly rol: RolUsuario;
  readonly activo: number | boolean;
  readonly creado_en: string;
  readonly actualizado_en: string;
}

export interface CreateUsuarioRequest {
  readonly nombre: string;
  readonly email: string;
  readonly password: string;
  readonly rol: RolUsuario;
  readonly activo: boolean;
}

export interface UpdateUsuarioRequest {
  readonly nombre: string;
  readonly rol: RolUsuario;
  readonly activo: boolean;
}

export interface AuditoriaEventoItem {
  readonly id: number;
  readonly usuario_id: number | null;
  readonly usuario_email: string | null;
  readonly accion: string;
  readonly entidad: string | null;
  readonly referencia_id: string | null;
  readonly detalle_json: unknown;
  readonly ip_origen: string | null;
  readonly creado_en: string;
}
