import { useEffect, useState, type FormEvent } from 'react';
import { fetchUnidadesCurriculares } from '../../api/publicApi';
import type {
  DataOrigin,
  TipoUnidadCurricular,
  UnidadCurricularItem,
} from '../../api/types';

const TIPO_UNIDAD_LABEL: Record<TipoUnidadCurricular, string> = {
  regular: 'Asignatura Regular',
  taller_desarrollo_humano: 'Taller Desarrollo Humano (0 UC)',
  proyecto_investigacion: 'Proyecto de Investigación',
};

export function CatalogoUnidadesPage() {
  const [searchInput, setSearchInput] = useState('');
  const [appliedQuery, setAppliedQuery] = useState('');
  const [tipoFilter, setTipoFilter] = useState<TipoUnidadCurricular | 'todos'>('todos');
  const [items, setItems] = useState<readonly UnidadCurricularItem[]>([]);
  const [origin, setOrigin] = useState<DataOrigin>('api');
  const [loading, setLoading] = useState(true);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);

  useEffect(() => {
    const controller = new AbortController();
    setLoading(true);
    setErrorMessage(null);

    void fetchUnidadesCurriculares(
      { q: appliedQuery, tipo_unidad: tipoFilter, limit: 50, offset: 0 },
      controller.signal,
    )
      .then((result) => {
        setItems(result.data.items);
        setOrigin(result.origin);
      })
      .catch((error: unknown) => {
        if (controller.signal.aborted) {
          return;
        }
        setErrorMessage(
          error instanceof Error ? error.message : 'No fue posible cargar el catálogo curricular.',
        );
      })
      .finally(() => {
        if (!controller.signal.aborted) {
          setLoading(false);
        }
      });

    return () => controller.abort();
  }, [appliedQuery, tipoFilter]);

  function handleSearchSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setAppliedQuery(searchInput);
  }

  return (
    <section className="card" aria-labelledby="catalogo-title">
      <div className="section-header">
        <div>
          <h2 id="catalogo-title" className="section-title">
            Catálogo Público de Unidades Curriculares UNEG
          </h2>
          <p className="section-desc">
            Búsqueda <code>FULLTEXT</code> por nombre y descripción curricular (incluye talleres de
            Desarrollo Humano de 0 UC según Art. 31).
          </p>
        </div>
        <span className={`badge ${origin === 'api' ? 'badge-api' : 'badge-mock'}`}>
          {origin === 'api' ? 'Fuente: API /api/v1 en vivo' : 'Fuente: Mock local de desarrollo'}
        </span>
      </div>

      <form className="filter-bar" onSubmit={handleSearchSubmit}>
        <input
          type="search"
          className="input"
          aria-label="Buscar unidad curricular por nombre o descripción"
          placeholder="Buscar por tema, código o palabra clave (ej. JSON, XML, Ecología)..."
          value={searchInput}
          onChange={(event) => setSearchInput(event.target.value)}
        />
        <select
          className="select"
          aria-label="Filtrar por tipo de unidad curricular"
          value={tipoFilter}
          onChange={(event) =>
            setTipoFilter(event.target.value as TipoUnidadCurricular | 'todos')
          }
        >
          <option value="todos">Todos los tipos</option>
          <option value="regular">Asignatura Regular</option>
          <option value="taller_desarrollo_humano">Taller Desarrollo Humano (0 UC)</option>
          <option value="proyecto_investigacion">Proyecto de Investigación</option>
        </select>
        <button type="submit" className="btn-primary">
          Buscar FULLTEXT
        </button>
      </form>

      {errorMessage !== null && (
        <div className="alert-error" role="alert">
          {errorMessage}
        </div>
      )}

      {loading ? (
        <p className="section-desc">Consultando unidades curriculares...</p>
      ) : items.length === 0 ? (
        <p className="section-desc">
          No se encontraron unidades curriculares para los criterios seleccionados.
        </p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Código</th>
                <th>Unidad Curricular</th>
                <th>Tipo</th>
                <th>Créditos</th>
                <th>Área / Departamento</th>
                {appliedQuery.trim() !== '' && <th>Relevancia FULLTEXT</th>}
              </tr>
            </thead>
            <tbody>
              {items.map((item) => (
                <tr key={item.asignatura_codigo}>
                  <td>
                    <strong>{item.asignatura_codigo}</strong>
                  </td>
                  <td>
                    <div>
                      <strong>{item.asignatura_nombre}</strong>
                    </div>
                    {item.descripcion && (
                      <div className="section-desc">{item.descripcion}</div>
                    )}
                  </td>
                  <td>
                    <span
                      className={`badge ${
                        item.tipo_unidad === 'taller_desarrollo_humano'
                          ? 'badge-workshop'
                          : 'badge-neutral'
                      }`}
                    >
                      {TIPO_UNIDAD_LABEL[item.tipo_unidad]}
                    </span>
                  </td>
                  <td>{item.creditos} UC</td>
                  <td>
                    <div>{item.area_conocimiento}</div>
                    <div className="section-desc">{item.departamento}</div>
                  </td>
                  {appliedQuery.trim() !== '' && (
                    <td>
                      {typeof item.relevancia === 'number'
                        ? item.relevancia.toFixed(2)
                        : '—'}
                    </td>
                  )}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </section>
  );
}
