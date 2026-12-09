import { useEffect, useState } from 'react';
import { ApiClientError } from './api/client';
import { fetchHealthStatus } from './api/publicApi';
import type { DataOrigin, HealthStatusResponse } from './api/types';
import { AcademicWorkspacePage } from './pages/academic/AcademicWorkspacePage';
import { AdminWorkspacePage } from './pages/admin/AdminWorkspacePage';
import { AuthProvider, ROLE_LABEL, useAuth } from './pages/auth/AuthContext';
import { LoginPage } from './pages/auth/LoginPage';
import { IntegrationWorkspacePage } from './pages/integration/IntegrationWorkspacePage';
import { CatalogoUnidadesPage } from './pages/public/CatalogoUnidadesPage';
import { EstadisticasAgregadasPage } from './pages/public/EstadisticasAgregadasPage';

type AppTab = 'catalogo' | 'estadisticas' | 'academico' | 'integracion' | 'admin' | 'auth';

function HubShell() {
  const { user, checkingSession, logout, hasAnyRole } = useAuth();
  const [activeTab, setActiveTab] = useState<AppTab>('catalogo');
  const [health, setHealth] = useState<HealthStatusResponse | null>(null);
  const [healthOrigin, setHealthOrigin] = useState<DataOrigin>('api');
  const [healthError, setHealthError] = useState<string | null>(null);

  useEffect(() => {
    const controller = new AbortController();

    void fetchHealthStatus(controller.signal)
      .then((result) => {
        setHealth(result.data);
        setHealthOrigin(result.origin);
        setHealthError(null);
      })
      .catch((error: unknown) => {
        if (controller.signal.aborted) {
          return;
        }
        const detail =
          error instanceof ApiClientError
            ? `DEGRADADO (HTTP ${error.status}: ${error.message})`
            : 'DEGRADADO (Error de salud del servicio)';
        setHealth(null);
        setHealthError(detail);
      });

    return () => controller.abort();
  }, []);

  const canAcademic = hasAnyRole(['consulta', 'operador_integracion', 'admin']);
  const canIntegration = hasAnyRole(['operador_integracion', 'admin']);
  const canAdmin = hasAnyRole(['admin']);

  function handleAuthenticated() {
    if (activeTab === 'auth') {
      setActiveTab('academico');
    }
  }

  return (
    <div className="app-shell">
      <header className="topbar">
        <div className="topbar-inner">
          <div>
            <h1 className="brand-title">Hub de Integración Académica — UNEG</h1>
            <p className="brand-subtitle">
              Portal Público Anónimo y Consola RBAC · Kardex Art. 34, Ingesta, XML y Administración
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
              className={`nav-btn ${activeTab === 'academico' ? 'active' : ''} ${!canAcademic ? 'locked' : ''}`}
              onClick={() => setActiveTab('academico')}
              title={
                canAcademic
                  ? 'Kardex UNEG por cédula, consultas nominales y exportación'
                  : 'Requiere sesión (consulta+)'
              }
            >
              Kardex y Consultas
            </button>
            <button
              type="button"
              className={`nav-btn ${activeTab === 'integracion' ? 'active' : ''} ${!canIntegration ? 'locked' : ''}`}
              onClick={() => setActiveTab('integracion')}
              title={
                canIntegration
                  ? 'Sincronización, monitor de ingesta, toggle mock y XML'
                  : 'Requiere rol operador_integracion o admin'
              }
            >
              Ingesta y XML
            </button>
            <button
              type="button"
              className={`nav-btn ${activeTab === 'admin' ? 'active' : ''} ${!canAdmin ? 'locked' : ''}`}
              onClick={() => setActiveTab('admin')}
              title={
                canAdmin
                  ? 'Sistemas fuente, almacenamientos (.env), usuarios y auditoría'
                  : 'Requiere rol admin'
              }
            >
              Administración
            </button>
            <button
              type="button"
              className={`nav-btn ${activeTab === 'auth' ? 'active' : ''}`}
              onClick={() => setActiveTab('auth')}
            >
              {user ? `Sesión (${user.rol})` : 'Iniciar sesión'}
            </button>
          </nav>
        </div>
      </header>

      <main className="main-content">
        <div className="status-strip">
          <div>
            <strong>Estado del Hub:</strong>{' '}
            {healthError
              ? healthError
              : health
                ? `${health.status.toUpperCase()} (${health.service})`
                : 'Verificando...'}
          </div>
          <div className="actions-row">
            {healthError ? (
              <span className="badge badge-danger">Health /api/v1 degradado</span>
            ) : (
              <span className={`badge ${healthOrigin === 'api' ? 'badge-api' : 'badge-mock'}`}>
                {healthOrigin === 'api' ? 'Health /api/v1 conectado' : 'Modo Mock Local'}
              </span>
            )}
            {checkingSession ? (
              <span className="badge badge-neutral">Verificando sesión...</span>
            ) : user ? (
              <>
                <span className="badge badge-api">
                  {user.nombre} · {ROLE_LABEL[user.rol]}
                </span>
                <button
                  type="button"
                  className="btn-chip"
                  onClick={() => void logout()}
                >
                  Salir
                </button>
              </>
            ) : (
              <button
                type="button"
                className="btn-chip"
                onClick={() => setActiveTab('auth')}
              >
                Sesión anónima · Entrar
              </button>
            )}
          </div>
        </div>

        {activeTab === 'catalogo' && <CatalogoUnidadesPage />}
        {activeTab === 'estadisticas' && <EstadisticasAgregadasPage />}
        {activeTab === 'academico' && <AcademicWorkspacePage />}
        {activeTab === 'integracion' && <IntegrationWorkspacePage />}
        {activeTab === 'admin' && <AdminWorkspacePage />}
        {activeTab === 'auth' && <LoginPage onAuthenticated={handleAuthenticated} />}
      </main>

      <footer className="footer">
        Universidad Nacional Experimental de Guayana (UNEG) — Sistema Destino de Integración
        Académica · Equipo 3
      </footer>
    </div>
  );
}

export function App() {
  return (
    <AuthProvider>
      <HubShell />
    </AuthProvider>
  );
}

export default App;
