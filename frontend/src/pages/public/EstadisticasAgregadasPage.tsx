import { useEffect, useState } from 'react';
import {
  fetchEstadisticasCompetencias,
  fetchLapsos,
  fetchRendimientoEvaluaciones,
} from '../../api/publicApi';
import type {
  CompetenciaEstadistica,
  DataOrigin,
  LapsoAcademico,
  MomentoEvaluativo,
  RendimientoEvaluacionItem,
  TipoLapsoAcademico,
} from '../../api/types';

const TIPO_LAPSO_LABEL: Record<TipoLapsoAcademico, string> = {
  semestre_regular: 'Semestre Regular',
  civa_intensivo: 'CIVA Intensivo',
  trimestre_postgrado: 'Trimestre Postgrado',
  modular_postgrado: 'Modular Postgrado',
};

const MOMENTO_LABEL: Record<MomentoEvaluativo, string> = {
  inicial: 'Inicial',
  procesos: 'Procesos',
  integrador: 'Integrador',
};

export function EstadisticasAgregadasPage() {
  const [lapsos, setLapsos] = useState<readonly LapsoAcademico[]>([]);
  const [selectedLapso, setSelectedLapso] = useState<string>('');
  const [competencias, setCompetencias] = useState<readonly CompetenciaEstadistica[]>([]);
  const [rendimiento, setRendimiento] = useState<readonly RendimientoEvaluacionItem[]>([]);
  const [origin, setOrigin] = useState<DataOrigin>('api');
  const [loadingLapsos, setLoadingLapsos] = useState(true);
  const [loadingStats, setLoadingStats] = useState(false);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);

  useEffect(() => {
    const controller = new AbortController();
    setLoadingLapsos(true);

    void fetchLapsos(controller.signal)
      .then((result) => {
        setLapsos(result.data.items);
        setOrigin(result.origin);
        const active = result.data.items.find((l) => l.activo) ?? result.data.items[0];
        if (active) {
          setSelectedLapso(active.codigo);
        }
      })
      .catch((error: unknown) => {
        if (controller.signal.aborted) {
          return;
        }
        setErrorMessage(
          error instanceof Error ? error.message : 'No fue posible cargar los lapsos académicos.',
        );
      })
      .finally(() => {
        if (!controller.signal.aborted) {
          setLoadingLapsos(false);
        }
      });

    return () => controller.abort();
  }, []);

  useEffect(() => {
    if (selectedLapso === '') {
      return;
    }

    const controller = new AbortController();
    setLoadingStats(true);
    setErrorMessage(null);

    void Promise.all([
      fetchEstadisticasCompetencias(selectedLapso, controller.signal),
      fetchRendimientoEvaluaciones(selectedLapso, controller.signal),
    ])
      .then(([compResult, rendResult]) => {
        setCompetencias(compResult.data.items);
        setRendimiento(rendResult.data.items);
        setOrigin(
          compResult.origin === 'api' && rendResult.origin === 'api' ? 'api' : 'mock',
        );
      })
      .catch((error: unknown) => {
        if (controller.signal.aborted) {
          return;
        }
        setErrorMessage(
          error instanceof Error
            ? error.message
            : 'No fue posible cargar las estadísticas agregadas.',
        );
      })
      .finally(() => {
        if (!controller.signal.aborted) {
          setLoadingStats(false);
        }
      });

    return () => controller.abort();
  }, [selectedLapso]);

  const currentLapso = lapsos.find((l) => l.codigo === selectedLapso);
  const totalEvaluaciones = competencias.reduce((acc, c) => acc + c.total_evaluaciones, 0);
  const totalComponentes = rendimiento.reduce((acc, r) => acc + r.total_registros, 0);

  return (
    <div>
      <section className="card" aria-labelledby="stats-title">
        <div className="section-header">
          <div>
            <h2 id="stats-title" className="section-title">
              Tablero Público de Estadísticas Agregadas UNEG
            </h2>
            <p className="section-desc">
              Resumen consolidado por competencias y desagregación <code>JSON_TABLE</code> por
              unidad curricular, momento y tipo de evaluación.
            </p>
          </div>
          <span className={`badge ${origin === 'api' ? 'badge-api' : 'badge-mock'}`}>
            {origin === 'api' ? 'Fuente: API /api/v1 en vivo' : 'Fuente: Mock local de desarrollo'}
          </span>
        </div>

        <div className="filter-bar">
          <div>
            <label htmlFor="lapso-selector" className="kpi-label">
              Lapso Académico UNEG
            </label>
            <select
              id="lapso-selector"
              className="select"
              disabled={loadingLapsos || lapsos.length === 0}
              value={selectedLapso}
              onChange={(event) => setSelectedLapso(event.target.value)}
            >
              {lapsos.map((lapso) => (
                <option key={lapso.codigo} value={lapso.codigo}>
                  {lapso.codigo} — {lapso.nombre} ({TIPO_LAPSO_LABEL[lapso.tipo_lapso]})
                </option>
              ))}
            </select>
          </div>

          {currentLapso && (
            <div className="kpi-card">
              <div className="kpi-label">Vigencia del Lapso</div>
              <div style={{ fontWeight: 600, fontSize: '0.92rem', marginTop: '0.2rem' }}>
                {currentLapso.fecha_inicio} → {currentLapso.fecha_fin}
              </div>
            </div>
          )}

          <div className="kpi-card">
            <div className="kpi-label">Registros Agregados</div>
            <div style={{ fontWeight: 700, fontSize: '1.1rem', marginTop: '0.15rem' }}>
              {totalEvaluaciones} comp. / {totalComponentes} eval.
            </div>
          </div>
        </div>

        {errorMessage !== null && (
          <div className="alert-error" role="alert">
            {errorMessage}
          </div>
        )}

        <div className="kpi-grid">
          <div className="kpi-card">
            <div className="kpi-label">Competencias Evaluadas</div>
            <div className="kpi-value">{competencias.length}</div>
          </div>
          <div className="kpi-card">
            <div className="kpi-label">Componentes JSON_TABLE</div>
            <div className="kpi-value">{rendimiento.length}</div>
          </div>
          <div className="kpi-card">
            <div className="kpi-label">Escala Oficial Destino</div>
            <div className="kpi-value">1 – 10 (Art. 27)</div>
          </div>
        </div>
      </section>

      <div className="grid-2" style={{ marginTop: '1.25rem' }}>
        <section className="card" aria-labelledby="competencias-title">
          <h3 id="competencias-title" className="section-title" style={{ fontSize: '1.08rem' }}>
            Rendimiento Agregado por Competencias
          </h3>
          <p className="section-desc" style={{ marginBottom: '0.9rem' }}>
            Agregado sobre el índice multivaluado <code>$.competencias[]</code> sin datos nominales.
          </p>

          {loadingStats ? (
            <p className="section-desc">Cargando estadísticas de competencias...</p>
          ) : competencias.length === 0 ? (
            <p className="section-desc">Sin estadísticas registradas para este lapso.</p>
          ) : (
            <div className="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th>Competencia</th>
                    <th>Aprobación</th>
                    <th>Prom. Art. 27</th>
                    <th>Prom. %</th>
                  </tr>
                </thead>
                <tbody>
                  {competencias.map((comp) => (
                    <tr key={comp.competencia}>
                      <td>
                        <strong>{comp.competencia}</strong>
                        <div className="section-desc">
                          {comp.total_aprobados} / {comp.total_evaluaciones} aprobados
                        </div>
                      </td>
                      <td>
                        <div>{comp.tasa_aprobacion_pct.toFixed(1)}%</div>
                        <div className="progress-track">
                          <div
                            className="progress-fill"
                            style={{ width: `${Math.min(100, Math.max(0, comp.tasa_aprobacion_pct))}%` }}
                          />
                        </div>
                      </td>
                      <td>
                        {comp.promedio_nota_definitiva > 0
                          ? comp.promedio_nota_definitiva.toFixed(2)
                          : 'A / NA'}
                      </td>
                      <td>{comp.promedio_porcentual.toFixed(1)}%</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </section>

        <section className="card" aria-labelledby="jsontable-title">
          <h3 id="jsontable-title" className="section-title" style={{ fontSize: '1.08rem' }}>
            Desagregación <code>JSON_TABLE</code> por Momento y Tipo
          </h3>
          <p className="section-desc" style={{ marginBottom: '0.9rem' }}>
            Promedio porcentual por actividad evaluativa (<code>inicial</code>,{' '}
            <code>procesos</code>, <code>integrador</code>).
          </p>

          {loadingStats ? (
            <p className="section-desc">Cargando desagregación JSON_TABLE...</p>
          ) : rendimiento.length === 0 ? (
            <p className="section-desc">Sin evaluaciones registradas para este lapso.</p>
          ) : (
            <div className="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th>Unidad Curricular</th>
                    <th>Momento</th>
                    <th>Tipo</th>
                    <th>Registros</th>
                    <th>Promedio %</th>
                  </tr>
                </thead>
                <tbody>
                  {rendimiento.map((row) => (
                    <tr
                      key={`${row.asignatura_codigo}-${row.momento}-${row.tipo_evaluacion}`}
                    >
                      <td>
                        <strong>{row.asignatura_codigo}</strong>
                        <div className="section-desc">{row.asignatura_nombre}</div>
                      </td>
                      <td>
                        <span className="badge badge-neutral">
                          {MOMENTO_LABEL[row.momento]}
                        </span>
                      </td>
                      <td>{row.tipo_evaluacion}</td>
                      <td>{row.total_registros}</td>
                      <td>
                        <strong>{row.promedio_porcentual_componente.toFixed(2)}%</strong>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </section>
      </div>

      <div className="notice-privacy" role="note">
        <strong>Privacidad Estudiantil UNEG:</strong> Este portal público muestra únicamente
        catálogo curricular y métricas agregadas anónimas. La consulta de Kardex individual por{' '}
        <code>cédula</code>, historial de calificaciones o importación XML requiere sesión
        autenticada (módulo habilitado en el Issue #13).
      </div>
    </div>
  );
}
