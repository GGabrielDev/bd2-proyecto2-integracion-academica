import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { fetchAlmacenamientos, upsertAlmacenamiento } from '../../api/adminApi';
import type { AlmacenamientoItem, DriverAlmacenamiento } from '../../api/types';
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

export function AlmacenamientosSection() {
  const [items, setItems] = useState<readonly AlmacenamientoItem[]>([]);
  const [loading, setLoading] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<unknown>(null);
  const [successMessage, setSuccessMessage] = useState<string | null>(null);

  const [codigo, setCodigo] = useState('');
  const [nombre, setNombre] = useState('');
  const [driver, setDriver] = useState<DriverAlmacenamiento>('local_mount');
  const [baseUri, setBaseUri] = useState('local://acervo-archivos');
  const [esPredeterminado, setEsPredeterminado] = useState(false);
  const [activo, setActivo] = useState(true);
  const [configText, setConfigText] = useState(
    '{\n  "base_path_env": "ARCHIVE_LOCAL_BASE_PATH"\n}',
  );

  const loadItems = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await fetchAlmacenamientos(false);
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

  function loadIntoEditor(item: AlmacenamientoItem) {
    setCodigo(item.codigo);
    setNombre(item.nombre);
    setDriver(item.driver as DriverAlmacenamiento);
    setBaseUri(item.base_uri);
    setEsPredeterminado(Boolean(item.es_predeterminado));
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
      const res = await upsertAlmacenamiento({
        codigo: codigo.trim(),
        nombre: nombre.trim(),
        driver,
        base_uri: baseUri.trim(),
        config_json: parsedConfig,
        es_predeterminado: esPredeterminado,
        activo,
      });
      setSuccessMessage(`Perfil de almacenamiento "${res.codigo}" guardado (ID #${res.id}).`);
      await loadItems();
    } catch (err) {
      setError(err);
    } finally {
      setSaving(false);
    }
  }

  return (
    <div>
      <section className="card" aria-labelledby="alm-list-title">
        <div className="section-header">
          <div>
            <h2 id="alm-list-title" className="section-title">
              Perfiles de Almacenamiento del Acervo (<code>almacenamientos</code>)
            </h2>
            <p className="section-desc">
              Drivers <code>local_mount</code>, <code>s3_compatible</code> y{' '}
              <code>remote_http</code> con credenciales referenciadas exclusivamente en{' '}
              <code>.env</code> (el backend rechaza secretos planos o rutas absolutas del SO).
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

        <ErrorBanner error={error} fallbackTitle="Error en almacenamientos" />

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
                <th>Driver</th>
                <th>Base URI</th>
                <th>Predeterminado</th>
                <th>Estado</th>
                <th>Referencias .env</th>
                <th>Editar</th>
              </tr>
            </thead>
            <tbody>
              {items.map((alm) => (
                <tr key={alm.id}>
                  <td>
                    <code>{alm.codigo}</code>
                    <div className="section-desc">{alm.nombre}</div>
                  </td>
                  <td>
                    <span className="badge badge-neutral">{alm.driver}</span>
                  </td>
                  <td>
                    <code>{alm.base_uri}</code>
                  </td>
                  <td>{alm.es_predeterminado ? 'Sí' : 'No'}</td>
                  <td>
                    <span className={`badge ${alm.activo ? 'badge-api' : 'badge-neutral'}`}>
                      {alm.activo ? 'Activo' : 'Inactivo'}
                    </span>
                  </td>
                  <td>
                    <details>
                      <summary style={{ cursor: 'pointer', fontSize: '0.84rem' }}>Ver JSON</summary>
                      <pre className="code-block">{stringifyConfig(alm.config_json)}</pre>
                    </details>
                  </td>
                  <td>
                    <button
                      type="button"
                      className="btn-chip"
                      onClick={() => loadIntoEditor(alm)}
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

      <section className="card" aria-labelledby="alm-form-title">
        <h3 id="alm-form-title" className="section-title" style={{ fontSize: '1.08rem' }}>
          Registrar o Actualizar Perfil de Almacenamiento
        </h3>
        <form onSubmit={handleSubmit} className="stack-form" style={{ marginTop: '0.9rem' }}>
          <div className="grid-2">
            <div className="form-field">
              <label className="field-label" htmlFor="alm-codigo">
                Código único
              </label>
              <input
                id="alm-codigo"
                className="input"
                required
                placeholder="local_default"
                value={codigo}
                onChange={(e) => setCodigo(e.target.value)}
              />
            </div>
            <div className="form-field">
              <label className="field-label" htmlFor="alm-nombre">
                Nombre del perfil
              </label>
              <input
                id="alm-nombre"
                className="input"
                required
                placeholder="Acervo Local Montado"
                value={nombre}
                onChange={(e) => setNombre(e.target.value)}
              />
            </div>
            <div className="form-field">
              <label className="field-label" htmlFor="alm-driver">
                Driver
              </label>
              <select
                id="alm-driver"
                className="select"
                value={driver}
                onChange={(e) => setDriver(e.target.value as DriverAlmacenamiento)}
              >
                <option value="local_mount">local_mount</option>
                <option value="s3_compatible">s3_compatible</option>
                <option value="remote_http">remote_http</option>
              </select>
            </div>
            <div className="form-field">
              <label className="field-label" htmlFor="alm-base-uri">
                Base URI lógica (sin rutas /var o /mnt)
              </label>
              <input
                id="alm-base-uri"
                className="input"
                required
                value={baseUri}
                onChange={(e) => setBaseUri(e.target.value)}
              />
            </div>
          </div>

          <div className="form-field">
            <label className="field-label" htmlFor="alm-config">
              config_json (únicamente nombres de variables <code>*_env</code>)
            </label>
            <textarea
              id="alm-config"
              className="textarea-code"
              rows={5}
              value={configText}
              onChange={(e) => setConfigText(e.target.value)}
            />
          </div>

          <div className="actions-row">
            <label style={{ display: 'flex', alignItems: 'center', gap: '0.5rem' }}>
              <input
                type="checkbox"
                checked={esPredeterminado}
                onChange={(e) => setEsPredeterminado(e.target.checked)}
              />
              Es predeterminado
            </label>
            <label style={{ display: 'flex', alignItems: 'center', gap: '0.5rem' }}>
              <input
                type="checkbox"
                checked={activo}
                onChange={(e) => setActivo(e.target.checked)}
              />
              Perfil activo
            </label>
          </div>

          <div>
            <button type="submit" className="btn-primary" disabled={saving}>
              {saving ? 'Guardando...' : 'Guardar Almacenamiento'}
            </button>
          </div>
        </form>
      </section>
    </div>
  );
}
