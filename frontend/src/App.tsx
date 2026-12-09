import { useEffect, useState } from 'react';
import { fetchHealthStatus } from './api/publicApi';
import type { DataOrigin, HealthStatusResponse } from './api/types';
import { CatalogoUnidadesPage } from './pages/public/CatalogoUnidadesPage';
import { EstadisticasAgregadasPage } from './pages/public/EstadisticasAgregadasPage';

type PublicTab = 'catalogo' | 'estadisticas';

export function App() {
  const [activeTab, setActiveTab] = useState<PublicTab>('catalogo');
  const [health, setHealth] = useState<HealthStatusResponse | null>(null);
  const [healthOrigin, setHealthOrigin] = useState<DataOrigin>('api');

  useEffect(() => {
    const controller = new AbortController();

    void fetchHealthStatus(controller.signal)
      .then((result) => {
        setHealth(result.data);
        setHealthOrigin(result.origin);
      })
      .catch(() => {
        // Silencioso: el indicador superior muestra estado pendiente si falla el healthcheck.
      });

    return () => controller.abort();
  }, []);

  return (
    <div className="app-shell">
      <header className="topbar">
        <div className="topbar-inner">
          <div>
            <h1 className="brand-title">Hub de Integración Académica — UNEG</h1>
            <p className="brand-subtitle">
              Portal Público Anónimo · Catálogo Curricular y Estadísticas Agregadas
            </p>
          </div>

          <nav className="nav-tabs" aria-label="Navegación principal">
            <button
              type="button"
              className={`nav-btn ${activeTab === 'catalogo' ? 'active' : ''}`}
              onClick={() => setActiveTab('catalogo')}
            >
              Catálogo Curricular
            </button>
            <button
              type="button"
              className={`nav-btn ${activeTab === 'estadisticas' ? 'active' : ''}`}
              onClick={() => setActiveTab('estadisticas')}
            >
              Estadísticas Agregadas
            </button>
            <button
              type="button"
              className="nav-btn locked"
              disabled
              title="Requiere autenticación (Issue #13)"
            >
              Kardex e Ingesta (Auth #13)
            </button>
          </nav>
        </div>
      </header>

      <main className="main-content">
        <div className="status-strip">
          <div>
            <strong>Estado del Hub:</strong>{' '}
            {health ? `${health.status.toUpperCase()} (${health.service})` : 'Verificando...'}
          </div>
          <span className={`badge ${healthOrigin === 'api' ? 'badge-api' : 'badge-mock'}`}>
            {healthOrigin === 'api' ? 'Health /api/v1 conectado' : 'Modo Mock Local'}
          </span>
        </div>

        {activeTab === 'catalogo' ? (
          <CatalogoUnidadesPage />
        ) : (
          <EstadisticasAgregadasPage />
        )}
      </main>

      <footer className="footer">
        Universidad Nacional Experimental de Guayana (UNEG) — Sistema Destino de Integración
        Académica · Equipo 3
      </footer>
    </div>
  );
}

export default App;
