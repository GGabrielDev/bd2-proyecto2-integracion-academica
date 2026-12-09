import {
  apiDownload,
  apiRequest,
  apiRequestText,
  type BinaryDownloadResult,
} from './client';
import type {
  CalificacionHistorialResponse,
  ConsultaBeneficiosResponse,
  ConsultaCompetenciasResponse,
  ExportActaFormat,
  KardexResponse,
} from './types';

export async function fetchKardexJson(
  cedula: string,
  periodo?: string,
  signal?: AbortSignal,
): Promise<KardexResponse> {
  const safeCedula = encodeURIComponent(cedula.trim());
  return apiRequest<KardexResponse>(`/api/v1/academico/estudiantes/${safeCedula}/kardex`, {
    query: { periodo: periodo?.trim() || undefined },
    signal,
  });
}

export async function downloadKardexHtml(
  cedula: string,
  periodo?: string,
): Promise<BinaryDownloadResult> {
  const safeCedula = encodeURIComponent(cedula.trim());
  return apiDownload(`/api/v1/academico/estudiantes/${safeCedula}/kardex.html`, {
    query: { periodo: periodo?.trim() || undefined },
    accept: 'text/html',
  });
}

export async function fetchCalificacionHistorial(
  calificacionId: number,
  signal?: AbortSignal,
): Promise<CalificacionHistorialResponse> {
  return apiRequest<CalificacionHistorialResponse>(
    `/api/v1/academico/calificaciones/${calificacionId}/historial`,
    { signal },
  );
}

export async function fetchConsultaBeneficios(params: {
  readonly tipo: string;
  readonly sede?: string;
  readonly estado?: string;
  readonly sort?: string;
  readonly limit?: number;
  readonly offset?: number;
}, signal?: AbortSignal): Promise<ConsultaBeneficiosResponse> {
  return apiRequest<ConsultaBeneficiosResponse>('/api/v1/academico/consultas/beneficios', {
    query: {
      tipo: params.tipo,
      sede: params.sede || undefined,
      estado: params.estado || undefined,
      sort: params.sort || undefined,
      limit: params.limit,
      offset: params.offset,
    },
    signal,
  });
}

export async function fetchConsultaCompetencias(params: {
  readonly periodo: string;
  readonly competencia: string;
  readonly modalidad?: string;
  readonly sort?: string;
  readonly limit?: number;
  readonly offset?: number;
}, signal?: AbortSignal): Promise<ConsultaCompetenciasResponse> {
  return apiRequest<ConsultaCompetenciasResponse>('/api/v1/academico/consultas/competencias', {
    query: {
      periodo: params.periodo,
      competencia: params.competencia,
      modalidad: params.modalidad || undefined,
      sort: params.sort || undefined,
      limit: params.limit,
      offset: params.offset,
    },
    signal,
  });
}

export async function exportActaDownload(params: {
  readonly asignatura: string;
  readonly lapso: string;
  readonly format: ExportActaFormat;
}): Promise<BinaryDownloadResult> {
  return apiDownload('/api/v1/export/acta', {
    query: {
      asignatura: params.asignatura.trim(),
      lapso: params.lapso.trim(),
      format: params.format,
    },
  });
}

export async function exportActaPreviewText(params: {
  readonly asignatura: string;
  readonly lapso: string;
  readonly format: ExportActaFormat;
}, signal?: AbortSignal): Promise<string> {
  return apiRequestText('/api/v1/export/acta', {
    query: {
      asignatura: params.asignatura.trim(),
      lapso: params.lapso.trim(),
      format: params.format,
    },
    signal,
  });
}
