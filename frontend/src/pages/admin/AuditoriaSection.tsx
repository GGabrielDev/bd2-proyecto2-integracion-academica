import { useCallback, useEffect, useState } from 'react';
import { fetchAuditoria } from '../../api/adminApi';
import type { AuditoriaEventoItem } from '../../api/types';
import { ErrorBanner } from '../auth/ErrorBanner';

function formatDetailJson(raw: unknown): string {
  if (raw === null || raw === undefined) {
    return '—';
  }
  if (typeof raw === 'string') {
    try {
      return JSON.stringify(JSON.parse(raw), null, 2);
    } catch {
      return raw;
    }
  }
  return JSON.stringify(raw, null, 2);
}

export function AuditoriaSection() {
  const [accion, setAccion] = useState('');
  const [entidad, setEntidad] = useState('');
  const [sort, setSort] = useState<'fecha_desc' | 'fecha_asc'>('fecha_desc');
  const [items, setItems] = useState<readonly AuditoriaEventoItem[]>([]);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<unknown>(null);

  const loadAuditoria = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await fetchAuditoria({
        limit: 50,
        accion: accion.trim() || undefined,
        entidad: entidad.trim() || undefined,
        sort,
      });
      setItems(res.items);
    } catch (err) {
      setError(err);
    } finally {
      setLoading(false);
    }
  }, [accion, entidad, sort]);

  useEffect(() => {
    void loadAuditoria();
  }, [loadAuditoria]);

  return (
    <section className="card" aria-labelledby="auditoria-title">
      <div className="section-header">
        <div>
          <h2 id="auditoria-title" className="section-title">
            Bitácora de Auditoría y Precedencia (<code>auditoria_eventos</code>)
          </h2>
          <p className="section-desc">
            Registro inmutable de inicios de sesión, conflictos de <em>Source of Truth</em>,
            alertas reglamentarias y reportes archivados.
          </p>
        </div>
        <button
          type="button"
          className="btn-secondary"
          disabled={loading}
          onClick={() => void loadAuditoria()}
        >
          {loading ? 'Cargando...' : 'Refrescar'}
        </button>
      </div>

      <div className="filter-bar-4" style={{ marginBottom: '1rem' }}>
        <input
          type="text"
          className="input"
          aria-label="Filtrar por acción"
          placeholder="Acción (ej. auth_login_ok)"
          value={accion}
          onChange={(e) => setAccion(e.target.value)}
        />
        <input
          type="text"
          className="input"
          aria-label="Filtrar por entidad"
          placeholder="Entidad (ej. usuarios, estudiantes)"
          value={entidad}
          onChange={(e) => setEntidad(e.target.value)}
        />
        <select
          className="select"
          aria-label="Orden de auditoría"
          value={sort}
          onChange={(e) => setSort(e.target.value as 'fecha_desc' | 'fecha_asc')}
        >
          <option value="fecha_desc">Más recientes primero</option>
          <option value="fecha_asc">Más antiguos primero</option>
        </select>
        <button
          type="button"
          className="btn-secondary"
          onClick={() => {
            setAccion('');
            setEntidad('');
          }}
        >
          Limpiar
        </button>
      </div>

      <ErrorBanner error={error} fallbackTitle="Error al cargar auditoría" />

      {items.length === 0 ? (
        <p className="section-desc">Sin eventos de auditoría para los filtros seleccionados.</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>ID</th>
                <th>Acción</th>
                <th>Entidad / Ref</th>
                <th>Usuario</th>
                <th>IP</th>
                <th>Detalle JSON</th>
                <th>Fecha</th>
              </tr>
            </thead>
            <tbody>
              {items.map((ev) => (
                <tr key={ev.id}>
                  <td>#{ev.id}</td>
                  <td>
                    <code>{ev.accion}</code>
                  </td>
                  <td>
                    <div>{ev.entidad ?? '—'}</div>
                    <div className="section-desc">{ev.referencia_id ?? '—'}</div>
                  </td>
                  <td>{ev.usuario_email ?? (ev.usuario_id ? `#${ev.usuario_id}` : 'sistema')}</td>
                  <td>{ev.ip_origen ?? '—'}</td>
                  <td>
                    <details>
                      <summary style={{ cursor: 'pointer', fontSize: '0.84rem' }}>Ver JSON</summary>
                      <pre className="code-block">{formatDetailJson(ev.detalle_json)}</pre>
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
  );
}
