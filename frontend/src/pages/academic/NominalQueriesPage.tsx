import { useState, type FormEvent } from 'react';
import {
  exportActaDownload,
  exportActaPreviewText,
  fetchConsultaBeneficios,
  fetchConsultaCompetencias,
} from '../../api/academicApi';
import { triggerBrowserDownload } from '../../api/client';
import type {
  BeneficioEstudianteItem,
  CompetenciaCalificacionItem,
  ExportActaFormat,
} from '../../api/types';
import { ErrorBanner } from '../auth/ErrorBanner';

const BENEFICIO_OPTIONS = [
  'beca_excelencia',
  'beca_basica',
  'beca_residencia',
  'ayudantia_formacion_integral',
  'ayudantia_basica_profesional',
  'ayudantia_deportiva',
  'ayudantia_cultural',
  'preparador',
  'estudiante_asesor',
] as const;

const SEDE_OPTIONS = [
  '',
  'Puerto Ordaz',
  'Ciudad Bolívar',
  'Guasipati',
  'El Callao',
] as const;

const CACE_OPTIONS = [
  'activo',
  'regimen_condicional',
  'inactivo',
  'no_inscrito',
  'retiro_temporal',
  'suspension_temporal',
  'retiro_definitivo',
  'suspension_definitiva',
  'egresado',
  'expulsado',
] as const;

interface NominalQueriesPageProps {
  readonly onOpenKardex?: (cedula: string) => void;
}

function parseCompetenciasList(raw: string | readonly string[]): readonly string[] {
  if (Array.isArray(raw)) {
    return raw.map(String);
  }
  if (typeof raw === 'string') {
    try {
      const decoded: unknown = JSON.parse(raw);
      if (Array.isArray(decoded)) {
        return decoded.map(String);
      }
    } catch {
      return [raw];
    }
  }
  return [];
}

export function NominalQueriesPage({ onOpenKardex }: NominalQueriesPageProps) {
  // 1. Consulta Beneficios (VIRTUAL)
  const [tipoBeneficio, setTipoBeneficio] = useState<string>('beca_excelencia');
  const [sede, setSede] = useState<string>('');
  const [estadoCace, setEstadoCace] = useState<string>('activo');
  const [beneficiosItems, setBeneficiosItems] = useState<readonly BeneficioEstudianteItem[]>([]);
  const [loadingBeneficios, setLoadingBeneficios] = useState(false);
  const [errorBeneficios, setErrorBeneficios] = useState<unknown>(null);

  // 2. Consulta Competencias (Multivaluado MEMBER OF)
  const [periodoComp, setPeriodoComp] = useState<string>('2026-I');
  const [competencia, setCompetencia] = useState<string>('modelado-json');
  const [modalidad, setModalidad] = useState<string>('');
  const [competenciasItems, setCompetenciasItems] = useState<
    readonly CompetenciaCalificacionItem[]
  >([]);
  const [loadingCompetencias, setLoadingCompetencias] = useState(false);
  const [errorCompetencias, setErrorCompetencias] = useState<unknown>(null);

  // 3. Exportador Acta (JSON / XML XSD / CSV anti-fórmula)
  const [actaAsignatura, setActaAsignatura] = useState('INF-4214');
  const [actaLapso, setActaLapso] = useState('2026-I');
  const [actaFormat, setActaFormat] = useState<ExportActaFormat>('xml');
  const [actaPreview, setActaPreview] = useState<string | null>(null);
  const [loadingExport, setLoadingExport] = useState(false);
  const [errorExport, setErrorExport] = useState<unknown>(null);

  async function handleBeneficiosSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setLoadingBeneficios(true);
    setErrorBeneficios(null);
    try {
      const res = await fetchConsultaBeneficios({
        tipo: tipoBeneficio,
        sede,
        estado: estadoCace,
      });
      setBeneficiosItems(res.items);
    } catch (err) {
      setBeneficiosItems([]);
      setErrorBeneficios(err);
    } finally {
      setLoadingBeneficios(false);
    }
  }

  async function handleCompetenciasSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setLoadingCompetencias(true);
    setErrorCompetencias(null);
    try {
      const res = await fetchConsultaCompetencias({
        periodo: periodoComp.trim(),
        competencia: competencia.trim(),
        modalidad,
      });
      setCompetenciasItems(res.items);
    } catch (err) {
      setCompetenciasItems([]);
      setErrorCompetencias(err);
    } finally {
      setLoadingCompetencias(false);
    }
  }

  async function handleDownloadActa() {
    setLoadingExport(true);
    setErrorExport(null);
    try {
      const res = await exportActaDownload({
        asignatura: actaAsignatura,
        lapso: actaLapso,
        format: actaFormat,
      });
      triggerBrowserDownload(
        res.blob,
        res.filename ?? `acta-${actaAsignatura.trim()}-${actaLapso.trim()}.${actaFormat}`,
      );
    } catch (err) {
      setErrorExport(err);
    } finally {
      setLoadingExport(false);
    }
  }

  async function handlePreviewActa(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setLoadingExport(true);
    setErrorExport(null);
    try {
      const text = await exportActaPreviewText({
        asignatura: actaAsignatura,
        lapso: actaLapso,
        format: actaFormat,
      });
      setActaPreview(text);
    } catch (err) {
      setActaPreview(null);
      setErrorExport(err);
    } finally {
      setLoadingExport(false);
    }
  }

  return (
    <div>
      {/* 1. Beneficios Socioeconómicos VIRTUAL */}
      <section className="card" aria-labelledby="beneficios-title">
        <div className="section-header">
          <div>
            <h2 id="beneficios-title" className="section-title">
              Consulta Nominal por Beneficios Socioeconómicos (<code>VIRTUAL</code>)
            </h2>
            <p className="section-desc">
              Filtra estudiantes mediante la columna generada indexada{' '}
              <code>beneficio_tipo_virtual</code> y estatus CACE.
            </p>
          </div>
        </div>

        <form className="filter-bar-4" onSubmit={handleBeneficiosSubmit}>
          <select
            className="select"
            aria-label="Tipo de beneficio BSEUNEG"
            value={tipoBeneficio}
            onChange={(event) => setTipoBeneficio(event.target.value)}
          >
            {BENEFICIO_OPTIONS.map((opt) => (
              <option key={opt} value={opt}>
                {opt}
              </option>
            ))}
          </select>
          <select
            className="select"
            aria-label="Filtrar por sede UNEG"
            value={sede}
            onChange={(event) => setSede(event.target.value)}
          >
            <option value="">Todas las sedes</option>
            {SEDE_OPTIONS.filter(Boolean).map((s) => (
              <option key={s} value={s}>
                {s}
              </option>
            ))}
          </select>
          <select
            className="select"
            aria-label="Estatus CACE"
            value={estadoCace}
            onChange={(event) => setEstadoCace(event.target.value)}
          >
            {CACE_OPTIONS.map((c) => (
              <option key={c} value={c}>
                {c}
              </option>
            ))}
          </select>
          <button type="submit" className="btn-primary" disabled={loadingBeneficios}>
            {loadingBeneficios ? 'Consultando...' : 'Filtrar Beneficios'}
          </button>
        </form>

        <ErrorBanner error={errorBeneficios} fallbackTitle="Error en consulta de beneficios" />

        {beneficiosItems.length > 0 && (
          <div className="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Cédula</th>
                  <th>Estudiante</th>
                  <th>Sede / Carrera</th>
                  <th>Estatus CACE</th>
                  <th>Beneficio</th>
                  <th>Cobertura / Horas</th>
                </tr>
              </thead>
              <tbody>
                {beneficiosItems.map((row) => (
                  <tr key={row.cedula}>
                    <td>
                      {onOpenKardex ? (
                        <button
                          type="button"
                          className="btn-link"
                          onClick={() => onOpenKardex(row.cedula)}
                        >
                          {row.cedula}
                        </button>
                      ) : (
                        <strong>{row.cedula}</strong>
                      )}
                    </td>
                    <td>
                      {row.nombres} {row.apellidos}
                    </td>
                    <td>
                      <div>{row.sede}</div>
                      <div className="section-desc">{row.proyecto_carrera}</div>
                    </td>
                    <td>
                      <span className="badge badge-neutral">{row.estado_academico}</span>
                    </td>
                    <td>
                      <span className="badge badge-workshop">{row.tipo_beneficio}</span>
                    </td>
                    <td>
                      {row.porcentaje_cobertura ?? '—'}% · {row.horas_semanales ?? 0} h/sem
                      {row.lapso_vigencia && (
                        <div className="section-desc">Lapso {row.lapso_vigencia}</div>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>

      {/* 2. Competencias Multivaluado MEMBER OF */}
      <section className="card" aria-labelledby="competencias-nominal-title">
        <div className="section-header">
          <div>
            <h2 id="competencias-nominal-title" className="section-title">
              Consulta Nominal por Competencias (<code>Multivaluado MEMBER OF</code>)
            </h2>
            <p className="section-desc">
              Búsqueda indexada sobre el arreglo JSON <code>$.competencias[]</code> y la columna
              virtual <code>modalidad_eval_virtual</code>.
            </p>
          </div>
        </div>

        <form className="filter-bar-4" onSubmit={handleCompetenciasSubmit}>
          <input
            type="text"
            className="input"
            aria-label="Periodo académico"
            placeholder="Lapso (ej. 2026-I)"
            value={periodoComp}
            onChange={(event) => setPeriodoComp(event.target.value)}
            required
          />
          <input
            type="text"
            className="input"
            aria-label="Competencia a buscar"
            placeholder="Competencia (ej. modelado-json)"
            value={competencia}
            onChange={(event) => setCompetencia(event.target.value)}
            required
          />
          <select
            className="select"
            aria-label="Modalidad de evaluación"
            value={modalidad}
            onChange={(event) => setModalidad(event.target.value)}
          >
            <option value="">Todas las modalidades</option>
            <option value="presencial">presencial</option>
            <option value="tutorial">tutorial</option>
            <option value="distancia">distancia</option>
            <option value="extraordinaria">extraordinaria</option>
          </select>
          <button type="submit" className="btn-primary" disabled={loadingCompetencias}>
            {loadingCompetencias ? 'Buscando...' : 'Consultar MEMBER OF'}
          </button>
        </form>

        <ErrorBanner error={errorCompetencias} fallbackTitle="Error en consulta de competencias" />

        {competenciasItems.length > 0 && (
          <div className="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Cédula</th>
                  <th>Asignatura</th>
                  <th>Modalidad</th>
                  <th>Nota UNEG</th>
                  <th>Aprobación</th>
                  <th>Competencias</th>
                </tr>
              </thead>
              <tbody>
                {competenciasItems.map((row) => (
                  <tr key={`${row.cedula}-${row.asignatura_codigo}-${row.periodo}`}>
                    <td>
                      {onOpenKardex ? (
                        <button
                          type="button"
                          className="btn-link"
                          onClick={() => onOpenKardex(row.cedula)}
                        >
                          {row.cedula}
                        </button>
                      ) : (
                        <strong>{row.cedula}</strong>
                      )}
                    </td>
                    <td>
                      <strong>{row.asignatura_codigo}</strong>
                      <div className="section-desc">{row.asignatura_nombre}</div>
                    </td>
                    <td>{row.modalidad}</td>
                    <td>
                      <strong>
                        {row.nota_definitiva !== null
                          ? `${row.nota_definitiva} / 10`
                          : row.tipo_resultado}
                      </strong>
                      {row.nota_porcentual !== null && (
                        <div className="section-desc">{row.nota_porcentual}%</div>
                      )}
                    </td>
                    <td>
                      <span className="badge badge-neutral">{row.estado_aprobacion}</span>
                    </td>
                    <td>
                      <div className="badges-wrap">
                        {parseCompetenciasList(row.competencias).map((c) => (
                          <span key={c} className="badge badge-neutral">
                            {c}
                          </span>
                        ))}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>

      {/* 3. Exportador Nominal de Acta (JSON / XML XSD / CSV) */}
      <section className="card" aria-labelledby="export-acta-title">
        <div className="section-header">
          <div>
            <h2 id="export-acta-title" className="section-title">
              Exportación Nominal de Acta Académica (JSON / XML XSD / CSV)
            </h2>
            <p className="section-desc">
              Genera actas oficiales desde <code>GET /api/v1/export/acta</code> con validación XSD
              1.0 (<code>acta-academica.xsd</code>) y neutralización anti-fórmula en CSV.
            </p>
          </div>
        </div>

        <form className="filter-bar-4" onSubmit={handlePreviewActa}>
          <input
            type="text"
            className="input"
            aria-label="Código de asignatura"
            placeholder="Asignatura (ej. INF-4214)"
            value={actaAsignatura}
            onChange={(event) => setActaAsignatura(event.target.value)}
            required
          />
          <input
            type="text"
            className="input"
            aria-label="Lapso académico"
            placeholder="Lapso (ej. 2026-I)"
            value={actaLapso}
            onChange={(event) => setActaLapso(event.target.value)}
            required
          />
          <select
            className="select"
            aria-label="Formato de exportación"
            value={actaFormat}
            onChange={(event) => setActaFormat(event.target.value as ExportActaFormat)}
          >
            <option value="xml">XML Institucional UNEG (XSD 1.0)</option>
            <option value="json">JSON Canónico UNEG</option>
            <option value="csv">CSV UTF-8 (Anti-fórmula)</option>
          </select>
          <div className="actions-row">
            <button type="submit" className="btn-secondary" disabled={loadingExport}>
              Previsualizar
            </button>
            <button
              type="button"
              className="btn-primary"
              disabled={loadingExport}
              onClick={() => void handleDownloadActa()}
            >
              Descargar {actaFormat.toUpperCase()}
            </button>
          </div>
        </form>

        <ErrorBanner error={errorExport} fallbackTitle="Error al exportar acta" />

        {actaPreview !== null && (
          <pre className="code-block" aria-label="Vista previa segura del acta exportada">
            {actaPreview}
          </pre>
        )}
      </section>
    </div>
  );
}
