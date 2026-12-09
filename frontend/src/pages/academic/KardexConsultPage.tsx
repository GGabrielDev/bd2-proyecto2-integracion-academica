import { useState, type FormEvent } from 'react';
import {
  downloadKardexHtml,
  fetchCalificacionHistorial,
  fetchKardexJson,
} from '../../api/academicApi';
import { triggerBrowserDownload } from '../../api/client';
import type {
  CalificacionHistorialItem,
  KardexRegistro,
  KardexResponse,
} from '../../api/types';
import { ErrorBanner } from '../auth/ErrorBanner';

interface KardexConsultPageProps {
  readonly initialCedula?: string;
}

function formatGrade(registro: KardexRegistro): string {
  if (registro.tipo_resultado === 'numerica' && registro.nota_definitiva !== null) {
    return `${registro.nota_definitiva} / 10`;
  }
  return registro.tipo_resultado;
}

function estadoBadgeClass(estado: string): string {
  if (estado === 'aprobado') {
    return 'badge-api';
  }
  if (estado === 'observacion_ob' || estado === 'en_curso') {
    return 'badge-mock';
  }
  if (estado === 'reprobado' || estado === 'no_presento') {
    return 'badge-danger';
  }
  return 'badge-neutral';
}

export function KardexConsultPage({ initialCedula = 'V-28456789' }: KardexConsultPageProps) {
  const [cedulaInput, setCedulaInput] = useState(initialCedula);
  const [periodoInput, setPeriodoInput] = useState('');
  const [kardex, setKardex] = useState<KardexResponse | null>(null);
  const [loading, setLoading] = useState(false);
  const [downloadingHtml, setDownloadingHtml] = useState(false);
  const [error, setError] = useState<unknown>(null);

  const [selectedCalifId, setSelectedCalifId] = useState<number | null>(null);
  const [historialItems, setHistorialItems] = useState<readonly CalificacionHistorialItem[]>([]);
  const [loadingHistorial, setLoadingHistorial] = useState(false);
  const [historialError, setHistorialError] = useState<unknown>(null);
  const [manualCalifId, setManualCalifId] = useState('');

  async function executeKardexLookup(cedula: string, periodo: string) {
    setError(null);
    setLoading(true);
    setSelectedCalifId(null);
    setHistorialItems([]);
    setHistorialError(null);

    try {
      const data = await fetchKardexJson(cedula, periodo);
      setKardex(data);
    } catch (err) {
      setKardex(null);
      setError(err);
    } finally {
      setLoading(false);
    }
  }

  function handleSearchSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (cedulaInput.trim() === '') {
      return;
    }
    void executeKardexLookup(cedulaInput, periodoInput);
  }

  function handleDownloadJson() {
    if (!kardex) {
      return;
    }
    const serialized = JSON.stringify(kardex, null, 2);
    const blob = new Blob([serialized], { type: 'application/json;charset=utf-8' });
    triggerBrowserDownload(blob, `kardex-${kardex.estudiante.cedula}.json`);
  }

  async function handleDownloadHtml() {
    if (!kardex) {
      return;
    }
    setDownloadingHtml(true);
    setError(null);
    try {
      const res = await downloadKardexHtml(kardex.estudiante.cedula, periodoInput);
      triggerBrowserDownload(
        res.blob,
        res.filename ?? `kardex-${kardex.estudiante.cedula}.html`,
      );
    } catch (err) {
      setError(err);
    } finally {
      setDownloadingHtml(false);
    }
  }

  async function loadHistorial(calificacionId: number) {
    setSelectedCalifId(calificacionId);
    setLoadingHistorial(true);
    setHistorialError(null);
    try {
      const res = await fetchCalificacionHistorial(calificacionId);
      setHistorialItems(res.items);
    } catch (err) {
      setHistorialItems([]);
      setHistorialError(err);
    } finally {
      setLoadingHistorial(false);
    }
  }

  function handleManualHistorialSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const parsed = Number.parseInt(manualCalifId.trim(), 10);
    if (!Number.isFinite(parsed) || parsed < 1) {
      return;
    }
    void loadHistorial(parsed);
  }

  return (
    <div>
      <section className="card" aria-labelledby="kardex-search-title">
        <div className="section-header">
          <div>
            <h2 id="kardex-search-title" className="section-title">
              Kardex Individual UNEG por Cédula (Índice Art. 34)
            </h2>
            <p className="section-desc">
              Consulta protegida por RBAC (<code>consulta+</code>). Calcula el Índice Académico
              ponderado a 2 decimales incluyendo reprobadas (Art. 34) y menciones (Art. 79).
            </p>
          </div>
          <div className="actions-row">
            {(['V-28456789', 'V-27123456', 'V-30987654'] as const).map((sampleCedula) => (
              <button
                key={sampleCedula}
                type="button"
                className="btn-chip"
                onClick={() => {
                  setCedulaInput(sampleCedula);
                  void executeKardexLookup(sampleCedula, periodoInput);
                }}
              >
                {sampleCedula}
              </button>
            ))}
          </div>
        </div>

        <form className="filter-bar" onSubmit={handleSearchSubmit}>
          <input
            type="text"
            className="input"
            aria-label="Cédula del estudiante UNEG"
            placeholder="Cédula única (ej. V-28456789)"
            value={cedulaInput}
            onChange={(event) => setCedulaInput(event.target.value)}
            required
          />
          <input
            type="text"
            className="input"
            aria-label="Lapso académico opcional"
            placeholder="Lapso opcional (ej. 2026-I)"
            value={periodoInput}
            onChange={(event) => setPeriodoInput(event.target.value)}
          />
          <button type="submit" className="btn-primary" disabled={loading}>
            {loading ? 'Consultando...' : 'Consultar Kardex'}
          </button>
        </form>

        <ErrorBanner error={error} fallbackTitle="Error al consultar Kardex" />

        {kardex && (
          <div style={{ marginTop: '1rem' }}>
            <div className="section-header">
              <div>
                <h3 style={{ margin: 0, color: 'var(--uneg-navy)' }}>
                  {kardex.estudiante.nombre_completo} ·{' '}
                  <code>{kardex.estudiante.cedula}</code>
                </h3>
                <p className="section-desc">
                  {kardex.estudiante.proyecto_carrera} · Sede {kardex.estudiante.sede} · Cohorte{' '}
                  {kardex.estudiante.cohorte} ({kardex.estudiante.nivel_estudio} /{' '}
                  {kardex.estudiante.tipo_alumno})
                </p>
              </div>
              <div className="actions-row">
                <span className="badge badge-neutral">
                  Estatus CACE: {kardex.estudiante.estado_academico}
                </span>
                {kardex.estudiante.beneficio_socioeconomico_tipo && (
                  <span className="badge badge-workshop">
                    BSEUNEG: {kardex.estudiante.beneficio_socioeconomico_tipo}
                  </span>
                )}
                <button type="button" className="btn-secondary" onClick={handleDownloadJson}>
                  Descargar JSON
                </button>
                <button
                  type="button"
                  className="btn-secondary"
                  disabled={downloadingHtml}
                  onClick={() => void handleDownloadHtml()}
                >
                  {downloadingHtml ? 'Descargando HTML...' : 'Descargar Kardex HTML'}
                </button>
              </div>
            </div>

            <div className="kpi-grid">
              <div className="kpi-card">
                <div className="kpi-label">Índice Académico (Art. 34)</div>
                <div className="kpi-value">
                  {kardex.resumen.indice_academico_art34 !== null
                    ? kardex.resumen.indice_academico_art34.toFixed(2)
                    : '—'}
                </div>
              </div>
              <div className="kpi-card">
                <div className="kpi-label">Mención Proyectada (Art. 79)</div>
                <div className="kpi-value" style={{ fontSize: '1.1rem' }}>
                  {kardex.resumen.mencion_proyectada ?? 'Sin mención aún'}
                </div>
              </div>
              <div className="kpi-card">
                <div className="kpi-label">Créditos Aprobados / Cursados</div>
                <div className="kpi-value">
                  {kardex.resumen.creditos_aprobados} / {kardex.resumen.creditos_cursados} UC
                </div>
              </div>
              <div className="kpi-card">
                <div className="kpi-label">Unidades Aprobadas / Cursadas</div>
                <div className="kpi-value">
                  {kardex.resumen.unidades_aprobadas} / {kardex.resumen.unidades_cursadas}
                </div>
              </div>
            </div>

            {kardex.historial_academico.length === 0 ? (
              <p className="section-desc">
                El estudiante no posee inscripciones/calificaciones registradas para el criterio
                seleccionado.
              </p>
            ) : (
              <div className="table-wrap">
                <table>
                  <thead>
                    <tr>
                      <th>Lapso</th>
                      <th>Unidad Curricular</th>
                      <th>UC / Intento</th>
                      <th>Nota UNEG</th>
                      <th>Asistencia</th>
                      <th>Estatus</th>
                      <th>Competencias y Alertas</th>
                      <th>Rectificaciones</th>
                    </tr>
                  </thead>
                  <tbody>
                    {kardex.historial_academico.map((reg) => (
                      <tr
                        key={`${reg.lapso}-${reg.asignatura_codigo}-${reg.seccion}-${reg.intento_numero}`}
                      >
                        <td>
                          <strong>{reg.lapso}</strong>
                          <div className="section-desc">Sec. {reg.seccion}</div>
                        </td>
                        <td>
                          <strong>{reg.asignatura_codigo}</strong>
                          <div>{reg.asignatura_nombre}</div>
                          <div className="section-desc">{reg.tipo_unidad}</div>
                        </td>
                        <td>
                          {reg.creditos} UC
                          <div className="section-desc">Intento #{reg.intento_numero}</div>
                        </td>
                        <td>
                          <strong>{formatGrade(reg)}</strong>
                          {reg.nota_porcentual !== null && (
                            <div className="section-desc">
                              {Number(reg.nota_porcentual).toFixed(2)}%
                            </div>
                          )}
                          <div className="section-desc">v{reg.version_calificacion}</div>
                        </td>
                        <td>
                          {reg.porcentaje_asistencia !== null
                            ? `${Number(reg.porcentaje_asistencia).toFixed(1)}%`
                            : '—'}
                        </td>
                        <td>
                          <span className={`badge ${estadoBadgeClass(reg.estado_aprobacion)}`}>
                            {reg.estado_aprobacion}
                          </span>
                        </td>
                        <td>
                          <div className="badges-wrap">
                            {reg.competencias.map((comp) => (
                              <span key={comp} className="badge badge-neutral">
                                {comp}
                              </span>
                            ))}
                          </div>
                          {reg.alertas_reglamentarias &&
                            reg.alertas_reglamentarias.length > 0 && (
                              <div style={{ marginTop: '0.35rem' }}>
                                {reg.alertas_reglamentarias.map((alerta) => (
                                  <div
                                    key={alerta}
                                    className="badge badge-mock"
                                    style={{ marginTop: '0.2rem' }}
                                  >
                                    {alerta}
                                  </div>
                                ))}
                              </div>
                            )}
                        </td>
                        <td>
                          {typeof reg.calificacion_id === 'number' ? (
                            <button
                              type="button"
                              className="btn-chip"
                              onClick={() => void loadHistorial(reg.calificacion_id as number)}
                            >
                              Ver historial #{reg.calificacion_id}
                            </button>
                          ) : (
                            <span className="section-desc">Consultar por ID abajo</span>
                          )}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </div>
        )}
      </section>

      <section className="card" aria-labelledby="historial-title">
        <div className="section-header">
          <div>
            <h3 id="historial-title" className="section-title" style={{ fontSize: '1.08rem' }}>
              Historial Inmutable de Calificaciones (<code>OB → definitiva</code>)
            </h3>
            <p className="section-desc">
              Traza transaccional en <code>calificacion_historial</code> por identificador de
              calificación.
            </p>
          </div>
          <form
            onSubmit={handleManualHistorialSubmit}
            style={{ display: 'flex', gap: '0.5rem', alignItems: 'center' }}
          >
            <input
              type="number"
              min={1}
              className="input"
              style={{ width: '170px' }}
              aria-label="ID de calificación para consultar historial"
              placeholder="ID calificación (ej. 1)"
              value={manualCalifId}
              onChange={(event) => setManualCalifId(event.target.value)}
            />
            <button type="submit" className="btn-secondary">
              Consultar ID
            </button>
          </form>
        </div>

        <ErrorBanner error={historialError} fallbackTitle="Error al consultar historial" />

        {loadingHistorial ? (
          <p className="section-desc">Cargando historial de rectificaciones...</p>
        ) : selectedCalifId === null ? (
          <p className="section-desc">
            Ingresa un ID de calificación para inspeccionar su historial de cambios o rectificación
            de nota <code>OB</code>.
          </p>
        ) : historialItems.length === 0 ? (
          <p className="section-desc">
            La calificación #{selectedCalifId} no registra rectificaciones previas en{' '}
            <code>calificacion_historial</code>.
          </p>
        ) : (
          <div className="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Versión</th>
                  <th>Resultado Anterior</th>
                  <th>Resultado Nuevo</th>
                  <th>Motivo</th>
                  <th>Evento ID</th>
                  <th>Registrado En</th>
                </tr>
              </thead>
              <tbody>
                {historialItems.map((h) => (
                  <tr key={h.id}>
                    <td>
                      <strong>v{h.version_numero}</strong>
                    </td>
                    <td>
                      {h.tipo_resultado_anterior ?? '—'}{' '}
                      {h.nota_anterior !== null ? `(${h.nota_anterior})` : ''}
                    </td>
                    <td>
                      <strong>
                        {h.tipo_resultado_nueva ?? '—'}{' '}
                        {h.nota_nueva !== null ? `(${h.nota_nueva})` : ''}
                      </strong>
                    </td>
                    <td>{h.motivo ?? '—'}</td>
                    <td>{h.evento_id ?? '—'}</td>
                    <td>{h.registrado_en}</td>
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
