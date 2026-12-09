import { apiRequest } from './client';
import type {
  AlmacenamientoItem,
  AuditoriaEventoItem,
  CreateUsuarioRequest,
  SistemaFuenteItem,
  UpdateUsuarioRequest,
  UpsertAlmacenamientoRequest,
  UpsertSistemaFuenteRequest,
  UsuarioAdminItem,
} from './types';

export async function fetchSistemasFuente(
  soloActivos = false,
  signal?: AbortSignal,
): Promise<{ readonly items: readonly SistemaFuenteItem[] }> {
  return apiRequest<{ readonly items: readonly SistemaFuenteItem[] }>('/api/v1/sistemas-fuente', {
    query: { solo_activos: soloActivos ? 'true' : 'false' },
    signal,
  });
}

export async function upsertSistemaFuente(
  payload: UpsertSistemaFuenteRequest,
): Promise<{ readonly id: number; readonly codigo: string }> {
  return apiRequest<{ readonly id: number; readonly codigo: string }>('/api/v1/sistemas-fuente', {
    method: 'POST',
    body: payload,
  });
}

export async function fetchAlmacenamientos(
  soloActivos = false,
  signal?: AbortSignal,
): Promise<{ readonly items: readonly AlmacenamientoItem[] }> {
  return apiRequest<{ readonly items: readonly AlmacenamientoItem[] }>('/api/v1/almacenamientos', {
    query: { solo_activos: soloActivos ? 'true' : 'false' },
    signal,
  });
}

export async function upsertAlmacenamiento(
  payload: UpsertAlmacenamientoRequest,
): Promise<{ readonly id: number; readonly codigo: string }> {
  return apiRequest<{ readonly id: number; readonly codigo: string }>('/api/v1/almacenamientos', {
    method: 'POST',
    body: payload,
  });
}

export async function fetchUsuarios(params: {
  readonly limit?: number;
  readonly offset?: number;
  readonly rol?: string;
  readonly sort?: string;
} = {}, signal?: AbortSignal): Promise<{ readonly total: number; readonly items: readonly UsuarioAdminItem[] }> {
  return apiRequest<{ readonly total: number; readonly items: readonly UsuarioAdminItem[] }>(
    '/api/v1/usuarios',
    {
      query: {
        limit: params.limit,
        offset: params.offset,
        rol: params.rol || undefined,
        sort: params.sort || undefined,
      },
      signal,
    },
  );
}

export async function createUsuario(
  payload: CreateUsuarioRequest,
): Promise<{ readonly id: number; readonly email: string; readonly rol: string }> {
  return apiRequest<{ readonly id: number; readonly email: string; readonly rol: string }>(
    '/api/v1/usuarios',
    {
      method: 'POST',
      body: payload,
    },
  );
}

export async function updateUsuario(
  id: number,
  payload: UpdateUsuarioRequest,
): Promise<{ readonly id: number; readonly updated: boolean }> {
  return apiRequest<{ readonly id: number; readonly updated: boolean }>(
    `/api/v1/usuarios/${id}`,
    {
      method: 'PUT',
      body: payload,
    },
  );
}

export async function fetchAuditoria(params: {
  readonly limit?: number;
  readonly offset?: number;
  readonly accion?: string;
  readonly entidad?: string;
  readonly sort?: 'fecha_desc' | 'fecha_asc';
} = {}, signal?: AbortSignal): Promise<{ readonly total: number; readonly items: readonly AuditoriaEventoItem[] }> {
  return apiRequest<{ readonly total: number; readonly items: readonly AuditoriaEventoItem[] }>(
    '/api/v1/auditoria',
    {
      query: {
        limit: params.limit,
        offset: params.offset,
        accion: params.accion || undefined,
        entidad: params.entidad || undefined,
        sort: params.sort,
      },
      signal,
    },
  );
}
