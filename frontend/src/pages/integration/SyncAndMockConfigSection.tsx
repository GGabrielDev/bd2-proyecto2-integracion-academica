import { useState } from 'react';
import {
  syncAllSources,
  syncSource,
  updateMockConfig,
} from '../../api/integrationApi';
import type {
  FuenteExternaCodigo,
  MockConfigState,
  SyncAllResponse,
  SyncBatchResult,
} from '../../api/types';
import { ErrorBanner } from '../auth/ErrorBanner';

interface SyncAndMockConfigSectionProps {
  readonly onSyncCompleted?: () => void;
}

function batchBadgeClass(estado: string): string {
  if (estado === 'completado') {
    return 'badge-api';
  }
  if (estado === 'parcial_con_errores' || estado === 'completado_con_advertencias') {
    return 'badge-mock';
  }
  if (estado === 'fallido') {
    return 'badge-danger';
  }
  return 'badge-neutral';
}

export function SyncAndMockConfigSection({ onSyncCompleted }: SyncAndMockConfigSectionProps) {
  const [simularCambio, setSimularCambio] = useState(false);
  const [incluirRotos, setIncluirRotos] = useState(false);
  const [mockState, setMockState] = useState<MockConfigState | null>(null);
  const [savingMock, setSavingMock] = useState(false);

  const [lmsMode, setLmsMode] = useState<'v1' | 'v2' | 'xml'>('v2');
  const [syncing, setSyncing] = useState(false);
  const [singleResult, setSingleResult] = useState<SyncBatchResult | null>(null);
  const [allResult, setAllResult] = useState<SyncAllResponse | null>(null);
  const [error, setError] = useState<unknown>(null);

  async function handleUpdateMockConfig(nextCambio: boolean, nextRotos: boolean) {
    setSavingMock(true);
    setError(null);
    try {
      const updated = await updateMockConfig({
        simular_cambio_atributo: nextCambio,
        incluir_rotos: nextRotos,
      });
      setSimularCambio(updated.simular_cambio_atributo);
      setIncluirRotos(updated.incluir_rotos);
      setMockState(updated);
    } catch (err) {
      setError(err);
    } finally {
      setSavingMock(false);
    }
  }

  async function handleSyncAll() {
    setSyncing(true);
    setError(null);
    setSingleResult(null);
    try {
      const res = await syncAllSources({
        simular_cambio_atributo: simularCambio,
        incluir_rotos: incluirRotos,
      });
      setAllResult(res);
      onSyncCompleted?.();
    } catch (err) {
      setAllResult(null);
      setError(err);
    } finally {
      setSyncing(false);
    }
  }

  async function handleSyncSingle(fuente: FuenteExternaCodigo) {
    setSyncing(true);
    setError(null);
    setAllResult(null);
    try {
      const res = await syncSource({
        fuente,
        version: fuente === 'ext_lms' ? lmsMode : undefined,
        format: fuente === 'ext_lms' ? (lmsMode === 'xml' ? 'xml' : 'json') : undefined,
        simular_cambio_atributo: simularCambio,
        incluir_rotos: incluirRotos,
      });
      setSingleResult(res);
      onSyncCompleted?.();
    } catch (err) {
      setSingleResult(null);
      setError(err);
      onSyncCompleted?.();
    } finally {
      setSyncing(false);
    }
  }

  return (
    <div>
      {/* Toggle en vivo /api/v1/mock/config */}
      <section className="card" aria-labelledby="mock-config-title">
        <div className="section-header">
          <div>
            <h2 id="mock-config-title" className="section-title">
              Simulador Externo en Vivo (<code>POST /api/v1/mock/config</code>)
            </h2>
            <p className="section-desc">
              Activa el cambio silencioso de atributo (<code>score_pct</code> →{' '}
              <code>renamed_grade_pct</code>) o inclusión de registros rotos para probar la
              detección pragmática sin corromper MySQL.
            </p>
          </div>
          {mockState && (
            <span className="badge badge-neutral">
              Actualizado: {mockState.updated_at}
            </span>
          )}
        </div>

        <div className="toggle-grid">
          <label className="toggle-card">
            <input
              type="checkbox"
              checked={simularCambio}
              disabled={savingMock}
              onChange={(event) => {
                const next = event.target.checked;
                setSimularCambio(next);
                void handleUpdateMockConfig(next, incluirRotos);
              }}
            />
            <div>
              <strong>Simular cambio silencioso de atributo (<code>simular_cambio_atributo</code>)</strong>
              <div className="section-desc">
                Renombra atributos obligatorios en <code>/mock/ext-lms/*</code> para validar
                rechazo <code>HTTP 422</code> y registro en <code>ingesta_eventos</code>.
              </div>
            </div>
          </label>

          <label className="toggle-card">
            <input
              type="checkbox"
              checked={incluirRotos}
              disabled={savingMock}
              onChange={(event) => {
                const next = event.target.checked;
                setIncluirRotos(next);
                void handleUpdateMockConfig(simularCambio, next);
              }}
            />
            <div>
              <strong>Incluir registros rotos mixtos (<code>incluir_rotos</code>)</strong>
              <div className="section-desc">
                Mezcla ítems inválidos en los lotes externos para comprobar aislamiento sin abortar
                registros válidos.
              </div>
            </div>
          </label>
        </div>
      </section>

      {/* Panel de Sincronización */}
      <section className="card" aria-labelledby="sync-panel-title">
        <div className="section-header">
          <div>
            <h2 id="sync-panel-title" className="section-title">
              Sincronización de Fuentes Externas Heterogéneas
            </h2>
            <p className="section-desc">
              Ejecuta el pipeline <strong>Staging → Adaptación → Validación Draft 2020-12/XSD →
              Reconciliación Source of Truth</strong> en orden topológico.
            </p>
          </div>
          <button
            type="button"
            className="btn-primary"
            disabled={syncing}
            onClick={() => void handleSyncAll()}
          >
            {syncing ? 'Sincronizando...' : 'Sincronizar Todo (Orden Topológico)'}
          </button>
        </div>

        <div className="kpi-grid">
          <div className="kpi-card">
            <div className="kpi-label">1. Identidad UNEG (Source of Truth)</div>
            <div style={{ fontWeight: 700, margin: '0.25rem 0 0.6rem' }}>
              <code>ext_admision</code>
            </div>
            <button
              type="button"
              className="btn-secondary"
              disabled={syncing}
              onClick={() => void handleSyncSingle('ext_admision')}
            >
              Sincronizar ext_admision
            </button>
          </div>

          <div className="kpi-card">
            <div className="kpi-label">2. Beneficios BSEUNEG</div>
            <div style={{ fontWeight: 700, margin: '0.25rem 0 0.6rem' }}>
              <code>ext_bienestar</code>
            </div>
            <button
              type="button"
              className="btn-secondary"
              disabled={syncing}
              onClick={() => void handleSyncSingle('ext_bienestar')}
            >
              Sincronizar ext_bienestar
            </button>
          </div>

          <div className="kpi-card">
            <div className="kpi-label">3. Lapsos, Materias e Inscripciones</div>
            <div style={{ fontWeight: 700, margin: '0.25rem 0 0.6rem' }}>
              <code>ext_registro</code>
            </div>
            <button
              type="button"
              className="btn-secondary"
              disabled={syncing}
              onClick={() => void handleSyncSingle('ext_registro')}
            >
              Sincronizar ext_registro
            </button>
          </div>

          <div className="kpi-card">
            <div className="kpi-label">4. Calificaciones y Actas</div>
            <div style={{ fontWeight: 700, margin: '0.25rem 0 0.4rem' }}>
              <code>ext_lms</code>
            </div>
            <div style={{ display: 'flex', gap: '0.4rem', flexWrap: 'wrap' }}>
              <select
                className="select"
                aria-label="Versión o formato de ext_lms"
                style={{ width: 'auto', flex: 1 }}
                value={lmsMode}
                onChange={(event) => setLmsMode(event.target.value as 'v1' | 'v2' | 'xml')}
              >
                <option value="v2">JSON v2 (0-20)</option>
                <option value="v1">JSON v1 (0-100)</option>
                <option value="xml">XML v2 (actas.xml)</option>
              </select>
              <button
                type="button"
                className="btn-secondary"
                disabled={syncing}
                onClick={() => void handleSyncSingle('ext_lms')}
              >
                Sincronizar
              </button>
            </div>
          </div>
        </div>

        <ErrorBanner error={error} fallbackTitle="Error de sincronización" />

        {singleResult && (
          <div className="alert-success" role="status">
            <strong>Fuente <code>{singleResult.sistema_fuente}</code>:</strong> lote{' '}
            <code>{singleResult.lote_uuid ?? singleResult.lote_id}</code> · estado{' '}
            <span className={`badge ${batchBadgeClass(singleResult.estado_lote)}`}>
              {singleResult.estado_lote}
            </span>{' '}
            · recibidos: {singleResult.total_recibidos ?? 0}, integrados:{' '}
            {singleResult.total_integrados ?? 0}, advertencias:{' '}
            {singleResult.total_advertencias ?? 0}, errores: {singleResult.total_errores ?? 0}.
          </div>
        )}

        {allResult && (
          <div style={{ marginTop: '1rem' }}>
            <div className="section-header">
              <h3 style={{ margin: 0, fontSize: '1.05rem', color: 'var(--uneg-navy)' }}>
                Resultado Sincronización Topológica ({allResult.order.join(' → ')})
              </h3>
              <span className={`badge ${batchBadgeClass(allResult.overall_status)}`}>
                {allResult.overall_status}
              </span>
            </div>
            <div className="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th>Fuente</th>
                    <th>Lote UUID</th>
                    <th>Estado</th>
                    <th>Recibidos</th>
                    <th>Integrados</th>
                    <th>Advertencias</th>
                    <th>Errores / Detalle</th>
                  </tr>
                </thead>
                <tbody>
                  {allResult.order.map((code) => {
                    const item = allResult.sources[code];
                    if (!item) {
                      return null;
                    }
                    return (
                      <tr key={code}>
                        <td>
                          <code>{item.sistema_fuente}</code>
                        </td>
                        <td>
                          <code>{item.lote_uuid ?? '—'}</code>
                        </td>
                        <td>
                          <span className={`badge ${batchBadgeClass(item.estado_lote)}`}>
                            {item.estado_lote}
                          </span>
                        </td>
                        <td>{item.total_recibidos ?? '—'}</td>
                        <td>{item.total_integrados ?? '—'}</td>
                        <td>{item.total_advertencias ?? '—'}</td>
                        <td>
                          {item.error ? (
                            <span style={{ color: '#991b1b' }}>{item.error}</span>
                          ) : (
                            item.total_errores ?? 0
                          )}
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          </div>
        )}
      </section>
    </div>
  );
}
