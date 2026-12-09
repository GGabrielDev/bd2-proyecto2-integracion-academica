import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { fetchSistemasFuente, upsertSistemaFuente } from '../../api/adminApi';
import type { DominioAutoritativo, SistemaFuenteItem } from '../../api/types';
import { ErrorBanner } from '../auth/ErrorBanner';

function stringifyConfig(raw: string | Record<string, unknown>): string {
  if (typeof raw === 'string') {
    try {
      return JSON.stringify(JSON.parse(raw), null, 2);
    } catch {
      return raw;
    }
  }
  return JSON.stringify(raw, null, 2);
}

export function SistemasFuenteSection() {
  const [items, setItems] = useState<readonly SistemaFuenteItem[]>([]);
  const [loading, setLoading] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<unknown>(null);
  const [successMessage, setSuccessMessage] = useState<string | null>(null);

  const [codigo, setCodigo] = useState('');
  const [nombre, setNombre] = useState('');
  const [dominio, setDominio] = useState<DominioAutoritativo>('calificaciones');
  const [versionActiva, setVersionActiva] = useState('v1');
  const [endpointBase, setEndpointBase] = useState('/mock/ext-lms');
  const [prioridad, setPrioridad] = useState(4);
  const [activo, setActivo] = useState(true);
  const [configText, setConfigText] = useState(
    '{\n  "base_url_env": "EXTERNAL_API_BASE_URL",\n  "token_env": "SOURCE_LMS_TOKEN"\n}',
  );

  const loadItems = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await fetchSistemasFuente(false);
      setItems(res.items);
    } catch (err) {
      setError(err);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void loadItems();
  }, [loadItems]);

  function loadIntoEditor(item: SistemaFuenteItem) {
    setCodigo(item.codigo);
    setNombre(item.nombre);
    setDominio(item.dominio_autoritativo as DominioAutoritativo);
    setVersionActiva(item.version_activa);
    setEndpointBase(item.endpoint_base);
    setPrioridad(item.prioridad_precedencia);
    setActivo(Boolean(item.activo));
    setConfigText(stringifyConfig(item.config_json));
    setSuccessMessage(null);
  }

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setSaving(true);
    setError(null);
    setSuccessMessage(null);

    let parsedConfig: Record<string, unknown>;
    try {
      const raw: unknown = JSON.parse(configText);
      if (typeof raw !== 'object' || raw === null || Array.isArray(raw)) {
        throw new Error('config_json debe ser un objeto JSON.');
      }
      parsedConfig = raw as Record<string, unknown>;
    } catch (err) {
      setError(err);
      setSaving(false);
      return;
    }

    try {
      const res = await upsertSistemaFuente({
        codigo: codigo.trim(),
        nombre: nombre.trim(),
        dominio_autoritativo: dominio,
        version_activa: versionActiva.trim(),
        endpoint_base: endpointBase.trim(),
        config_json: parsedConfig,
        prioridad_precedencia: prioridad,
        activo,
      });
      setSuccessMessage(`Sistema fuente "${res.codigo}" guardado (ID #${res.id}).`);
      await loadItems();
    } catch (err) {
      setError(err);
    } finally {
      setSaving(false);
    }
  }

  return (
    <div>
      <section className="card" aria-labelledby="sf-list-title">
        <div className="section-header">
          <div>
            <h2 id="sf-list-title" className="section-title">
              Sistemas Fuente Externos (<code>sistemas_fuente</code>)
            </h2>
            <p className="section-desc">
              Precedencia <em>Source of Truth</em> y referencias <code>*_env</code> hacia{' '}
              <code>.env</code> (cero secretos planos en MySQL).
            </p>
          </div>
          <button
            type="button"
            className="btn-secondary"
            disabled={loading}
            onClick={() => void loadItems()}
          >
            Refrescar
          </button>
        </div>

        <ErrorBanner error={error} fallbackTitle="Error en sistemas fuente" />

        {successMessage && (
          <div className="alert-success" role="status">
            {successMessage}
          </div>
        )}

        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Código / Nombre</th>
                <th>Dominio Autoritativo</th>
                <th>Versión</th>
                <th>Endpoint Base</th>
                <th>Prioridad</th>
                <th>Estado</th>
                <th>Config (.env)</th>
                <th>Editar</th>
              </tr>
            </thead>
            <tbody>
              {items.map((sf) => (
                <tr key={sf.id}>
                  <td>
                    <code>{sf.codigo}</code>
                    <div className="section-desc">{sf.nombre}</div>
                  </td>
                  <td>{sf.dominio_autoritativo}</td>
                  <td>{sf.version_activa}</td>
                  <td>
                    <code>{sf.endpoint_base}</code>
                  </td>
                  <td>{sf.prioridad_precedencia}</td>
                  <td>
                    <span className={`badge ${sf.activo ? 'badge-api' : 'badge-neutral'}`}>
                      {sf.activo ? 'Activo' : 'Inactivo'}
                    </span>
                  </td>
                  <td>
                    <details>
                      <summary style={{ cursor: 'pointer', fontSize: '0.84rem' }}>Ver JSON</summary>
                      <pre className="code-block">{stringifyConfig(sf.config_json)}</pre>
                    </details>
                  </td>
                  <td>
                    <button
                      type="button"
                      className="btn-chip"
                      onClick={() => loadIntoEditor(sf)}
                    >
                      Cargar
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </section>

      <section className="card" aria-labelledby="sf-form-title">
        <h3 id="sf-form-title" className="section-title" style={{ fontSize: '1.08rem' }}>
          Registrar o Actualizar Sistema Fuente
        </h3>
        <form onSubmit={handleSubmit} className="stack-form" style={{ marginTop: '0.9rem' }}>
          <div className="grid-2">
            <div className="form-field">
              <label className="field-label" htmlFor="sf-codigo">
                Código único
              </label>
              <input
                id="sf-codigo"
                className="input"
                required
                placeholder="ext_lms"
                value={codigo}
                onChange={(e) => setCodigo(e.target.value)}
              />
            </div>
            <div className="form-field">
              <label className="field-label" htmlFor="sf-nombre">
                Nombre descriptivo
              </label>
              <input
                id="sf-nombre"
                className="input"
                required
                placeholder="LMS y Evaluaciones Externas"
                value={nombre}
                onChange={(e) => setNombre(e.target.value)}
              />
            </div>
            <div className="form-field">
              <label className="field-label" htmlFor="sf-dominio">
                Dominio autoritativo
              </label>
              <select
                id="sf-dominio"
                className="select"
                value={dominio}
                onChange={(e) => setDominio(e.target.value as DominioAutoritativo)}
              >
                <option value="estudiantes">estudiantes</option>
                <option value="beneficios_estudiantiles">beneficios_estudiantiles</option>
                <option value="inscripciones">inscripciones</option>
                <option value="calificaciones">calificaciones</option>
              </select>
            </div>
            <div className="form-field">
              <label className="field-label" htmlFor="sf-version">
                Versión activa
              </label>
              <input
                id="sf-version"
                className="input"
                required
                value={versionActiva}
                onChange={(e) => setVersionActiva(e.target.value)}
              />
            </div>
            <div className="form-field">
              <label className="field-label" htmlFor="sf-endpoint">
                Endpoint base (sin rutas absolutas del SO)
              </label>
              <input
                id="sf-endpoint"
                className="input"
                required
                value={endpointBase}
                onChange={(e) => setEndpointBase(e.target.value)}
              />
            </div>
            <div className="form-field">
              <label className="field-label" htmlFor="sf-prioridad">
                Prioridad precedencia
              </label>
              <input
                id="sf-prioridad"
                type="number"
                min={1}
                max={20}
                className="input"
                value={prioridad}
                onChange={(e) => setPrioridad(Number.parseInt(e.target.value, 10) || 1)}
              />
            </div>
          </div>

          <div className="form-field">
            <label className="field-label" htmlFor="sf-config">
              config_json (solo referencias <code>*_env</code>, ej. <code>token_env</code>)
            </label>
            <textarea
              id="sf-config"
              className="textarea-code"
              rows={5}
              value={configText}
              onChange={(e) => setConfigText(e.target.value)}
            />
          </div>

          <label style={{ display: 'flex', alignItems: 'center', gap: '0.5rem' }}>
            <input
              type="checkbox"
              checked={activo}
              onChange={(e) => setActivo(e.target.checked)}
            />
            Sistema fuente activo
          </label>

          <div>
            <button type="submit" className="btn-primary" disabled={saving}>
              {saving ? 'Guardando...' : 'Guardar Sistema Fuente'}
            </button>
          </div>
        </form>
      </section>
    </div>
  );
}
