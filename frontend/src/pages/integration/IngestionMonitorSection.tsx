import { useCallback, useEffect, useState } from 'react';
import {
  fetchIngestaEventos,
  fetchIngestaLotes,
  fetchReporteOperativo,
} from '../../api/integrationApi';
import type {
  IngestaEventoItem,
  IngestaLoteItem,
  ReporteOperativoItem,
} from '../../api/types';
import { ErrorBanner } from '../auth/ErrorBanner';

function eventBadgeClass(estado: string): string {
  if (estado === 'integrado') {
    return 'badge-api';
  }
  if (estado === 'advertencia_adaptacion' || estado === 'omitido_precedencia') {
    return 'badge-mock';
  }
  if (estado === 'error_adaptacion' || estado === 'dependencia_faltante') {
    return 'badge-danger';
  }
  return 'badge-neutral';
}

function formatJsonSafe(value: unknown): string {
  if (value === null || value === undefined) {
    return '—';
  }
  if (typeof value === 'string') {
    try {
      const parsed: unknown = JSON.parse(value);
      return JSON.stringify(parsed, null, 2);
    } catch {
      return value;
    }
  }
  try {
    return JSON.stringify(value, null, 2);
  } catch {
    return String(value);
  }
}

export function IngestionMonitorSection({ refreshKey = 0 }: { readonly refreshKey?: number }) {
  const [lotesFuente, setLotesFuente] = useState('');
  const [lotes, setLotes] = useState<readonly IngestaLoteItem[]>([]);
  const [selectedLoteId, setSelectedLoteId] = useState<string>('');
  const [estadoFiltro, setEstadoFiltro] = useState('');
  const [entidadFiltro, setEntidadFiltro] = useState('');
  const [eventos, setEventos] = useState<readonly IngestaEventoItem[]>([]);
  const [reporteOp, setReporteOp] = useState<readonly ReporteOperativoItem[]>([]);

  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<unknown>(null);

  const loadMonitorData = useCallback(async () => {
    setLoading(true);
    setError(null);
    const parsedLote =
      selectedLoteId.trim() !== '' && /^\d+$/.test(selectedLoteId.trim())
        ? Number.parseInt(selectedLoteId.trim(), 10)
        : undefined;

    try {
      const [lotesRes, eventosRes, opRes] = await Promise.all([
        fetchIngestaLotes({ limit: 30, fuente: lotesFuente || undefined }),
        fetchIngestaEventos({
          limit: 50,
          lote_id: parsedLote,
          estado: estadoFiltro || undefined,
          entidad_tipo: entidadFiltro || undefined,
        }),
        fetchReporteOperativo({
          fuente: lotesFuente || undefined,
          estado: estadoFiltro || undefined,
        }),
      ]);
      setLotes(lotesRes.items);
      setEventos(eventosRes.items);
      setReporteOp(opRes.items);
    } catch (err) {
      setError(err);
    } finally {
      setLoading(false);
    }
  }, [lotesFuente, selectedLoteId, estadoFiltro, entidadFiltro]);

  useEffect(() => {
    void loadMonitorData();
  }, [loadMonitorData, refreshKey]);

  return (
    <div>
      <ErrorBanner error={error} fallbackTitle="Error en monitor de ingesta" />

      {/* 1. Reporte Operativo Agregado */}
      <section className="card" aria-labelledby="reporte-op-title">
        <div className="section-header">
          <div>
            <h2 id="reporte-op-title" className="section-title">
              Resumen Operativo de Ingesta y Adaptación
            </h2>
            <p className="section-desc">
              Conteo agrupado por sistema fuente, versión de contrato, estado y{' '}
              <code>motivo_error</code>.
            </p>
          </div>
          <button
            type="button"
            className="btn-secondary"
            disabled={loading}
            onClick={() => void loadMonitorData()}
          >
            {loading ? 'Actualizando...' : 'Refrescar Monitor'}
          </button>
        </div>

        {reporteOp.length === 0 ? (
          <p className="section-desc">Sin eventos de ingesta registrados aún.</p>
        ) : (
          <div className="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Fuente</th>
                  <th>Contrato</th>
                  <th>Estado</th>
                  <th>Motivo Error</th>
                  <th>Total Eventos</th>
                  <th>Último Evento</th>
                </tr>
              </thead>
              <tbody>
                {reporteOp.map((row, idx) => (
                  <tr
                    key={`${row.sistema_fuente}-${row.version_contrato}-${row.estado}-${row.motivo_error ?? idx}`}
                  >
                    <td>
                      <code>{row.sistema_fuente}</code>
                    </td>
                    <td>{row.version_contrato}</td>
                    <td>
                      <span className={`badge ${eventBadgeClass(row.estado)}`}>{row.estado}</span>
                    </td>
                    <td>{row.motivo_error ?? '—'}</td>
                    <td>
                      <strong>{row.total_eventos}</strong>
                    </td>
                    <td>{row.ultimo_evento}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>

      {/* 2. Lotes de Ingesta (ingesta_lotes) */}
      <section className="card" aria-labelledby="lotes-title">
        <div className="section-header">
          <div>
            <h2 id="lotes-title" className="section-title">
              Lotes de Ingesta (<code>ingesta_lotes</code>)
            </h2>
            <p className="section-desc">
              Snapshots crudos respaldados en el Acervo (<code>snapshot_storage_key</code> +{' '}
              <code>SHA-256</code>). Haz clic en un lote para filtrar sus eventos.
            </p>
          </div>
          <select
            className="select"
            style={{ width: '220px' }}
            aria-label="Filtrar lotes por fuente"
            value={lotesFuente}
            onChange={(event) => setLotesFuente(event.target.value)}
          >
            <option value="">Todas las fuentes</option>
            <option value="ext_admision">ext_admision</option>
            <option value="ext_bienestar">ext_bienestar</option>
            <option value="ext_registro">ext_registro</option>
            <option value="ext_lms">ext_lms</option>
          </select>
        </div>

        {lotes.length === 0 ? (
          <p className="section-desc">No hay lotes de ingesta para el filtro actual.</p>
        ) : (
          <div className="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>ID / UUID</th>
                  <th>Fuente</th>
                  <th>Estado</th>
                  <th>Rec / Int / Adv / Err</th>
                  <th>Snapshot Acervo (SHA-256)</th>
                  <th>Iniciado</th>
                  <th>Acción</th>
                </tr>
              </thead>
              <tbody>
                {lotes.map((lote) => (
                  <tr key={lote.id}>
                    <td>
                      <strong>#{lote.id}</strong>
                      <div className="section-desc">
                        <code>{lote.uuid_lote}</code>
                      </div>
                    </td>
                    <td>
                      <code>{lote.sistema_fuente}</code>
                      <div className="section-desc">{lote.version_contrato}</div>
                    </td>
                    <td>
                      <span className={`badge ${eventBadgeClass(lote.estado_lote === 'completado' ? 'integrado' : lote.estado_lote === 'fallido' ? 'error_adaptacion' : 'advertencia_adaptacion')}`}>
                        {lote.estado_lote}
                      </span>
                    </td>
                    <td>
                      {lote.total_recibidos} / {lote.total_integrados} /{' '}
                      {lote.total_advertencias} / <strong>{lote.total_errores}</strong>
                    </td>
                    <td>
                      {lote.snapshot_storage_key ? (
                        <div>
                          <code>{lote.snapshot_storage_key}</code>
                          <div className="section-desc">
                            {lote.snapshot_sha256?.slice(0, 16)}…
                          </div>
                        </div>
                      ) : (
                        '—'
                      )}
                    </td>
                    <td>{lote.iniciado_en}</td>
                    <td>
                      <button
                        type="button"
                        className="btn-chip"
                        onClick={() => setSelectedLoteId(String(lote.id))}
                      >
                        Filtrar eventos
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>

      {/* 3. Bitácora de Eventos (ingesta_eventos) */}
      <section className="card" aria-labelledby="eventos-title">
        <div className="section-header">
          <div>
            <h2 id="eventos-title" className="section-title">
              Bitácora de Eventos de Adaptación (<code>ingesta_eventos</code>)
            </h2>
            <p className="section-desc">
              Inspección de <code>advertencia_adaptacion</code>, <code>error_adaptacion</code>,{' '}
              <code>dependencia_faltante</code> y su payload crudo preservado.
            </p>
          </div>
        </div>

        <div className="filter-bar-4" style={{ marginBottom: '1rem' }}>
          <input
            type="text"
            className="input"
            aria-label="Filtrar eventos por ID de lote"
            placeholder="Lote ID (opcional)"
            value={selectedLoteId}
            onChange={(event) => setSelectedLoteId(event.target.value)}
          />
          <select
            className="select"
            aria-label="Filtrar por estado de evento"
            value={estadoFiltro}
            onChange={(event) => setEstadoFiltro(event.target.value)}
          >
            <option value="">Todos los estados</option>
            <option value="integrado">integrado</option>
            <option value="advertencia_adaptacion">advertencia_adaptacion</option>
            <option value="error_adaptacion">error_adaptacion</option>
            <option value="dependencia_faltante">dependencia_faltante</option>
            <option value="omitido_precedencia">omitido_precedencia</option>
          </select>
          <select
            className="select"
            aria-label="Filtrar por tipo de entidad"
            value={entidadFiltro}
            onChange={(event) => setEntidadFiltro(event.target.value)}
          >
            <option value="">Todas las entidades</option>
            <option value="estudiante">estudiante</option>
            <option value="beneficio_socioeconomico">beneficio_socioeconomico</option>
            <option value="asignatura">asignatura</option>
            <option value="periodo_academico">periodo_academico</option>
            <option value="inscripcion">inscripcion</option>
            <option value="calificacion">calificacion</option>
            <option value="acta_xml">acta_xml</option>
          </select>
          <button
            type="button"
            className="btn-secondary"
            onClick={() => {
              setSelectedLoteId('');
              setEstadoFiltro('');
              setEntidadFiltro('');
            }}
          >
            Limpiar filtros
          </button>
        </div>

        {eventos.length === 0 ? (
          <p className="section-desc">Sin eventos que coincidan con los filtros.</p>
        ) : (
          <div className="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>ID / Lote</th>
                  <th>Entidad / Clave</th>
                  <th>Estado</th>
                  <th>Motivo Error</th>
                  <th>Payload Crudo & Errores</th>
                  <th>Fecha</th>
                </tr>
              </thead>
              <tbody>
                {eventos.map((ev) => (
                  <tr key={ev.id}>
                    <td>
                      <strong>#{ev.id}</strong>
                      <div className="section-desc">Lote #{ev.lote_id}</div>
                    </td>
                    <td>
                      <div>{ev.entidad_tipo}</div>
                      <code>{ev.clave_natural}</code>
                    </td>
                    <td>
                      <span className={`badge ${eventBadgeClass(ev.estado)}`}>{ev.estado}</span>
                    </td>
                    <td>{ev.motivo_error ?? '—'}</td>
                    <td>
                      <details>
                        <summary style={{ cursor: 'pointer', fontSize: '0.84rem' }}>
                          Ver payload / diagnóstico
                        </summary>
                        {ev.errores_json !== null && ev.errores_json !== undefined && (
                          <pre className="code-block">{formatJsonSafe(ev.errores_json)}</pre>
                        )}
                        <pre className="code-block">{formatJsonSafe(ev.payload_raw_json)}</pre>
                      </details>
                    </td>
                    <td>{ev.creado_en}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
    </div>
  );
}
