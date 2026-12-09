import { useCallback, useEffect, useState, type ChangeEvent, type FormEvent } from 'react';
import { triggerBrowserDownload } from '../../api/client';
import {
  archiveReport,
  downloadArchivedReport,
  fetchReportesArchivados,
  importActaXml,
} from '../../api/integrationApi';
import type {
  ArchiveReportResponse,
  FormatoReporte,
  ImportActaXmlResponse,
  ReporteArchivadoItem,
  TipoReporteArchivado,
} from '../../api/types';
import { ErrorBanner } from '../auth/ErrorBanner';

const SAMPLE_UNEG_XML = `<?xml version="1.0" encoding="UTF-8"?>
<actaAcademica xmlns="https://uneg-academico.local/ns/acta/1.0"
               lapso="2026-I"
               sede="Puerto Ordaz"
               fuenteOrigen="hub-uneg-v1"
               schemaVersion="1.0">
  <unidadCurricular codigo="INF-4214" tipo="regular">
    <nombre>Bases de Datos II</nombre>
    <creditos>4</creditos>
    <departamento>Ciencia y Tecnología</departamento>
  </unidadCurricular>
  <calificaciones>
    <calificacion cedula="V-28456789">
      <tipoResultado>numerica</tipoResultado>
      <notaDefinitiva>8</notaDefinitiva>
      <notaPorcentual>78.50</notaPorcentual>
      <porcentajeAsistencia>92.50</porcentajeAsistencia>
      <estadoAprobacion>aprobado</estadoAprobacion>
      <modalidad>presencial</modalidad>
      <competencias>
        <competencia>modelado-json</competencia>
        <competencia>sql-avanzado</competencia>
      </competencias>
      <evaluaciones>
        <evaluacion momento="inicial" instrumento="auto_evaluacion" tipo="taller" ponderacion="0.15">
          <titulo>Diagnóstico Relacional</titulo>
          <notaPorcentaje>80.00</notaPorcentaje>
        </evaluacion>
      </evaluaciones>
    </calificacion>
  </calificaciones>
</actaAcademica>`;

const SAMPLE_EXTERNAL_XML = `<?xml version="1.0" encoding="UTF-8"?>
<externalAcademicReport term="2026-I" scale="0-20">
  <course code="INF-4214" name="Bases de Datos II" />
  <records>
    <studentRecord dni="V-28456789" modality="in_person" attendance="92.5">
      <score kind="numeric">15.70</score>
      <skills>
        <skill>modelado-json</skill>
        <skill>sql-avanzado</skill>
      </skills>
      <items>
        <item stage="initial" method="self" type="workshop" weight="0.15" pct="80.00">Diagnóstico Relacional</item>
      </items>
    </studentRecord>
  </records>
</externalAcademicReport>`;

export function XmlImportAndReportsSection({ onImported }: { readonly onImported?: () => void }) {
  // Importador XML
  const [xmlContent, setXmlContent] = useState(SAMPLE_UNEG_XML);
  const [sendMode, setSendMode] = useState<'xml' | 'json'>('xml');
  const [importing, setImporting] = useState(false);
  const [importResult, setImportResult] = useState<ImportActaXmlResponse | null>(null);
  const [importError, setImportError] = useState<unknown>(null);

  // Gestor de Reportes Archivados
  const [tipoReporte, setTipoReporte] = useState<TipoReporteArchivado>('kardex');
  const [formato, setFormato] = useState<FormatoReporte>('html');
  const [cedulaParam, setCedulaParam] = useState('V-28456789');
  const [periodoParam, setPeriodoParam] = useState('2026-I');
  const [asignaturaParam, setAsignaturaParam] = useState('INF-4214');
  const [archiving, setArchiving] = useState(false);
  const [archivedCreated, setArchivedCreated] = useState<ArchiveReportResponse | null>(null);

  const [tipoFiltro, setTipoFiltro] = useState('');
  const [reportes, setReportes] = useState<readonly ReporteArchivadoItem[]>([]);
  const [loadingReportes, setLoadingReportes] = useState(false);
  const [reportError, setReportError] = useState<unknown>(null);

  const loadReportes = useCallback(async () => {
    setLoadingReportes(true);
    setReportError(null);
    try {
      const res = await fetchReportesArchivados({
        limit: 30,
        tipo_reporte: tipoFiltro || undefined,
      });
      setReportes(res.items);
    } catch (err) {
      setReportError(err);
    } finally {
      setLoadingReportes(false);
    }
  }, [tipoFiltro]);

  useEffect(() => {
    void loadReportes();
  }, [loadReportes]);

  function handleFileChange(event: ChangeEvent<HTMLInputElement>) {
    const file = event.target.files?.[0];
    if (!file) {
      return;
    }
    const reader = new FileReader();
    reader.onload = () => {
      if (typeof reader.result === 'string') {
        setXmlContent(reader.result);
      }
    };
    reader.readAsText(file, 'UTF-8');
  }

  async function handleImportSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setImporting(true);
    setImportError(null);
    setImportResult(null);
    try {
      const res = await importActaXml(xmlContent, sendMode);
      setImportResult(res);
      onImported?.();
    } catch (err) {
      setImportError(err);
      onImported?.();
    } finally {
      setImporting(false);
    }
  }

  async function handleArchiveSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setArchiving(true);
    setReportError(null);
    setArchivedCreated(null);

    const parametros: Record<string, string> = {};
    if (tipoReporte === 'kardex') {
      parametros.cedula = cedulaParam.trim();
      if (periodoParam.trim() !== '') {
        parametros.periodo_codigo = periodoParam.trim();
      }
    } else if (tipoReporte === 'acta_xml') {
      parametros.asignatura = asignaturaParam.trim();
      parametros.lapso = periodoParam.trim();
    } else if (tipoReporte === 'rendimiento_asignatura') {
      parametros.periodo_codigo = periodoParam.trim() || '2026-I';
    }

    try {
      const created = await archiveReport({
        tipo_reporte: tipoReporte,
        formato,
        parametros,
      });
      setArchivedCreated(created);
      await loadReportes();
    } catch (err) {
      setReportError(err);
    } finally {
      setArchiving(false);
    }
  }

  async function handleDownloadReport(uuid: string, fmt: string) {
    setReportError(null);
    try {
      const res = await downloadArchivedReport(uuid);
      triggerBrowserDownload(res.blob, res.filename ?? `reporte-${uuid}.${fmt}`);
    } catch (err) {
      setReportError(err);
    }
  }

  return (
    <div>
      {/* 1. Importador de Acta XML */}
      <section className="card" aria-labelledby="xml-import-title">
        <div className="section-header">
          <div>
            <h2 id="xml-import-title" className="section-title">
              Importador Seguro de Actas XML (<code>POST /api/v1/import/acta-xml</code>)
            </h2>
            <p className="section-desc">
              Soporta XML institucional UNEG (<code>&lt;actaAcademica&gt;</code> validado contra{' '}
              <code>acta-academica.xsd</code>) y XML externo heterogéneo (
              <code>&lt;externalAcademicReport&gt;</code>) con blindaje anti-XXE estricto.
            </p>
          </div>
          <div className="actions-row">
            <button
              type="button"
              className="btn-chip"
              onClick={() => setXmlContent(SAMPLE_UNEG_XML)}
            >
              Plantilla UNEG XSD
            </button>
            <button
              type="button"
              className="btn-chip"
              onClick={() => setXmlContent(SAMPLE_EXTERNAL_XML)}
            >
              Plantilla XML Externo
            </button>
          </div>
        </div>

        <ErrorBanner error={importError} fallbackTitle="Error al importar XML" />

        {importResult && (
          <div className="alert-success" role="status">
            <strong>Acta XML importada:</strong> raíz <code>{importResult.formato_origen}</code> ·
            lote <code>{importResult.lote_uuid}</code> · estado{' '}
            <span className="badge badge-api">{importResult.estado_lote}</span> · integrados:{' '}
            {importResult.total_integrados}, advertencias: {importResult.total_advertencias},
            errores: {importResult.total_errores}.
          </div>
        )}

        <form onSubmit={handleImportSubmit} className="stack-form">
          <div className="filter-bar">
            <input
              type="file"
              accept=".xml,application/xml,text/xml"
              className="input"
              aria-label="Seleccionar archivo XML"
              onChange={handleFileChange}
            />
            <select
              className="select"
              aria-label="Modo de envío XML"
              value={sendMode}
              onChange={(event) => setSendMode(event.target.value as 'xml' | 'json')}
            >
              <option value="xml">Content-Type: application/xml</option>
              <option value="json">Content-Type: application/json (&#123; xml &#125;)</option>
            </select>
            <button type="submit" className="btn-primary" disabled={importing}>
              {importing ? 'Validando e importando...' : 'Importar Acta XML'}
            </button>
          </div>

          <textarea
            className="textarea-code"
            rows={12}
            aria-label="Contenido XML del acta"
            value={xmlContent}
            onChange={(event) => setXmlContent(event.target.value)}
            required
          />
        </form>
      </section>

      {/* 2. Gestor de Reportes Archivados */}
      <section className="card" aria-labelledby="reports-manager-title">
        <div className="section-header">
          <div>
            <h2 id="reports-manager-title" className="section-title">
              Gestor de Reportes Archivados (<code>ArchiveStorageInterface</code>)
            </h2>
            <p className="section-desc">
              Genera, valida y archiva reportes verificados con MIME real y{' '}
              <code>checksum_sha256</code> fuera de <code>public/</code>.
            </p>
          </div>
        </div>

        <ErrorBanner error={reportError} fallbackTitle="Error en gestor de reportes" />

        {archivedCreated && (
          <div className="alert-success" role="status">
            <strong>Reporte archivado:</strong> <code>{archivedCreated.uuid_reporte}</code> ·
            clave <code>{archivedCreated.storage_key}</code> · SHA-256{' '}
            <code>{archivedCreated.checksum_sha256.slice(0, 16)}…</code>
          </div>
        )}

        <form onSubmit={handleArchiveSubmit} className="filter-bar-4" style={{ marginBottom: '1rem' }}>
          <select
            className="select"
            aria-label="Tipo de reporte a archivar"
            value={tipoReporte}
            onChange={(event) => setTipoReporte(event.target.value as TipoReporteArchivado)}
          >
            <option value="kardex">kardex</option>
            <option value="acta_xml">acta_xml</option>
            <option value="rendimiento_asignatura">rendimiento_asignatura</option>
            <option value="auditoria_ingesta">auditoria_ingesta</option>
          </select>

          <select
            className="select"
            aria-label="Formato de reporte"
            value={formato}
            onChange={(event) => setFormato(event.target.value as FormatoReporte)}
          >
            <option value="html">HTML</option>
            <option value="json">JSON</option>
            <option value="xml">XML</option>
            <option value="csv">CSV</option>
          </select>

          {tipoReporte === 'kardex' ? (
            <input
              type="text"
              className="input"
              aria-label="Cédula para Kardex archivado"
              placeholder="Cédula (ej. V-28456789)"
              value={cedulaParam}
              onChange={(event) => setCedulaParam(event.target.value)}
              required
            />
          ) : tipoReporte === 'acta_xml' ? (
            <input
              type="text"
              className="input"
              aria-label="Asignatura para acta archivada"
              placeholder="Asignatura (ej. INF-4214)"
              value={asignaturaParam}
              onChange={(event) => setAsignaturaParam(event.target.value)}
              required
            />
          ) : (
            <input
              type="text"
              className="input"
              aria-label="Periodo para reporte"
              placeholder="Periodo (ej. 2026-I)"
              value={periodoParam}
              onChange={(event) => setPeriodoParam(event.target.value)}
            />
          )}

          <button type="submit" className="btn-primary" disabled={archiving}>
            {archiving ? 'Archivando...' : 'Generar y Archivar'}
          </button>
        </form>

        <div className="section-header">
          <h3 style={{ margin: 0, fontSize: '1rem', color: 'var(--uneg-navy)' }}>
            Historial de Reportes en Acervo
          </h3>
          <div className="actions-row">
            <select
              className="select"
              style={{ width: '210px' }}
              aria-label="Filtrar reportes archivados por tipo"
              value={tipoFiltro}
              onChange={(event) => setTipoFiltro(event.target.value)}
            >
              <option value="">Todos los tipos</option>
              <option value="kardex">kardex</option>
              <option value="acta_xml">acta_xml</option>
              <option value="rendimiento_asignatura">rendimiento_asignatura</option>
              <option value="auditoria_ingesta">auditoria_ingesta</option>
            </select>
            <button
              type="button"
              className="btn-secondary"
              disabled={loadingReportes}
              onClick={() => void loadReportes()}
            >
              Refrescar
            </button>
          </div>
        </div>

        {reportes.length === 0 ? (
          <p className="section-desc">Sin reportes archivados aún.</p>
        ) : (
          <div className="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>UUID / Tipo</th>
                  <th>Formato / MIME</th>
                  <th>Storage Key</th>
                  <th>Tamaño / SHA-256</th>
                  <th>Fecha</th>
                  <th>Descarga</th>
                </tr>
              </thead>
              <tbody>
                {reportes.map((rep) => (
                  <tr key={rep.uuid_reporte}>
                    <td>
                      <strong>{rep.tipo_reporte}</strong>
                      <div className="section-desc">
                        <code>{rep.uuid_reporte}</code>
                      </div>
                    </td>
                    <td>
                      <span className="badge badge-neutral">{rep.formato}</span>
                      <div className="section-desc">{rep.mime_type}</div>
                    </td>
                    <td>
                      <code>{rep.storage_key}</code>
                    </td>
                    <td>
                      {rep.tamano_bytes} B
                      <div className="section-desc">
                        <code>{rep.checksum_sha256.slice(0, 16)}…</code>
                      </div>
                    </td>
                    <td>{rep.creado_en}</td>
                    <td>
                      <button
                        type="button"
                        className="btn-secondary"
                        onClick={() => void handleDownloadReport(rep.uuid_reporte, rep.formato)}
                      >
                        Descargar
                      </button>
                    </td>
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
