import {
  apiDownload,
  apiRequest,
  type BinaryDownloadResult,
} from './client';
import type {
  ArchiveReportRequest,
  ArchiveReportResponse,
  FuenteExternaCodigo,
  ImportActaXmlResponse,
  IngestaEventosResponse,
  IngestaLotesResponse,
  MockConfigState,
  MockConfigUpdateRequest,
  ReporteOperativoResponse,
  ReportesArchivadosResponse,
  SyncAllResponse,
  SyncBatchResult,
  SyncSourceRequest,
} from './types';

export async function syncSource(payload: SyncSourceRequest): Promise<SyncBatchResult> {
  return apiRequest<SyncBatchResult>('/api/v1/ingesta/sincronizar', {
    method: 'POST',
    body: payload,
  });
}

export async function syncAllSources(options: {
  readonly simular_cambio_atributo?: boolean;
  readonly incluir_rotos?: boolean;
} = {}): Promise<SyncAllResponse> {
  return apiRequest<SyncAllResponse>('/api/v1/ingesta/sincronizar-todo', {
    method: 'POST',
    body: options,
  });
}

export async function pushWebhookPayload(
  fuente: FuenteExternaCodigo,
  payload: Record<string, unknown>,
): Promise<Record<string, unknown>> {
  return apiRequest<Record<string, unknown>>(`/api/v1/ingesta/webhook/${fuente}`, {
    method: 'POST',
    body: payload,
  });
}

export async function updateMockConfig(
  payload: MockConfigUpdateRequest,
): Promise<MockConfigState> {
  return apiRequest<MockConfigState>('/api/v1/mock/config', {
    method: 'POST',
    body: payload,
  });
}

export async function fetchIngestaLotes(params: {
  readonly limit?: number;
  readonly offset?: number;
  readonly fuente?: string;
} = {}, signal?: AbortSignal): Promise<IngestaLotesResponse> {
  return apiRequest<IngestaLotesResponse>('/api/v1/ingesta/lotes', {
    query: {
      limit: params.limit,
      offset: params.offset,
      fuente: params.fuente || undefined,
    },
    signal,
  });
}

export async function fetchIngestaEventos(params: {
  readonly limit?: number;
  readonly offset?: number;
  readonly lote_id?: number;
  readonly estado?: string;
  readonly entidad_tipo?: string;
} = {}, signal?: AbortSignal): Promise<IngestaEventosResponse> {
  return apiRequest<IngestaEventosResponse>('/api/v1/ingesta/eventos', {
    query: {
      limit: params.limit,
      offset: params.offset,
      lote_id: params.lote_id,
      estado: params.estado || undefined,
      entidad_tipo: params.entidad_tipo || undefined,
    },
    signal,
  });
}

export async function fetchReporteOperativo(params: {
  readonly desde?: string;
  readonly fuente?: string;
  readonly estado?: string;
} = {}, signal?: AbortSignal): Promise<ReporteOperativoResponse> {
  return apiRequest<ReporteOperativoResponse>('/api/v1/ingesta/reporte-operativo', {
    query: {
      desde: params.desde || undefined,
      fuente: params.fuente || undefined,
      estado: params.estado || undefined,
    },
    signal,
  });
}

export async function importActaXml(
  xmlContent: string,
  mode: 'xml' | 'json' = 'xml',
): Promise<ImportActaXmlResponse> {
  if (mode === 'json') {
    return apiRequest<ImportActaXmlResponse>('/api/v1/import/acta-xml', {
      method: 'POST',
      body: { xml: xmlContent },
    });
  }

  return apiRequest<ImportActaXmlResponse>('/api/v1/import/acta-xml', {
    method: 'POST',
    rawBody: xmlContent,
    contentType: 'application/xml; charset=UTF-8',
  });
}

export async function fetchReportesArchivados(params: {
  readonly limit?: number;
  readonly offset?: number;
  readonly tipo_reporte?: string;
} = {}, signal?: AbortSignal): Promise<ReportesArchivadosResponse> {
  return apiRequest<ReportesArchivadosResponse>('/api/v1/reportes', {
    query: {
      limit: params.limit,
      offset: params.offset,
      tipo_reporte: params.tipo_reporte || undefined,
    },
    signal,
  });
}

export async function archiveReport(
  payload: ArchiveReportRequest,
): Promise<ArchiveReportResponse> {
  return apiRequest<ArchiveReportResponse>('/api/v1/reportes/archivar', {
    method: 'POST',
    body: payload,
  });
}

export async function downloadArchivedReport(uuid: string): Promise<BinaryDownloadResult> {
  const safeUuid = encodeURIComponent(uuid.trim());
  return apiDownload(`/api/v1/reportes/${safeUuid}/descargar`);
}
