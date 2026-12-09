import { useState, type FormEvent } from 'react';
import { ApiClientError } from '../../api/client';
import { ROLE_LABEL, useAuth } from './AuthContext';
import { ErrorBanner } from './ErrorBanner';

interface LoginPageProps {
  readonly onAuthenticated?: () => void;
}

export function LoginPage({ onAuthenticated }: LoginPageProps) {
  const { user, login, logout, sessionNotice, clearSessionNotice } = useAuth();
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<unknown>(null);

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setError(null);
    clearSessionNotice();

    if (email.trim() === '' || password === '') {
      setError(new ApiClientError('Ingresa tu correo institucional y contraseña.', 400));
      return;
    }

    setSubmitting(true);
    try {
      await login(email, password);
      setPassword('');
      onAuthenticated?.();
    } catch (err) {
      setError(err);
    } finally {
      setSubmitting(false);
    }
  }

  if (user) {
    return (
      <section className="card" aria-labelledby="session-active-title">
        <div className="section-header">
          <div>
            <h2 id="session-active-title" className="section-title">
              Sesión RBAC Activa
            </h2>
            <p className="section-desc">
              Cookie segura <code>HttpOnly</code> verificada contra <code>/api/v1/auth/me</code>.
            </p>
          </div>
          <span className="badge badge-api">{ROLE_LABEL[user.rol]}</span>
        </div>

        <div className="kpi-grid">
          <div className="kpi-card">
            <div className="kpi-label">Usuario</div>
            <div style={{ fontWeight: 700, marginTop: '0.2rem' }}>{user.nombre}</div>
          </div>
          <div className="kpi-card">
            <div className="kpi-label">Correo</div>
            <div style={{ fontWeight: 600, marginTop: '0.2rem' }}>{user.email}</div>
          </div>
          <div className="kpi-card">
            <div className="kpi-label">Rol RBAC</div>
            <div style={{ fontWeight: 700, marginTop: '0.2rem' }}>
              <code>{user.rol}</code>
            </div>
          </div>
        </div>

        <button type="button" className="btn-secondary" onClick={() => void logout()}>
          Cerrar sesión
        </button>
      </section>
    );
  }

  return (
    <section className="card auth-card" aria-labelledby="login-title">
      <div className="section-header">
        <div>
          <h2 id="login-title" className="section-title">
            Acceso Autenticado RBAC — Hub UNEG
          </h2>
          <p className="section-desc">
            Autenticación <code>Argon2id</code> con cookie <code>HttpOnly; SameSite=Lax</code> para
            consultar Kardex por <code>cédula</code>, operar ingesta/XML y administrar fuentes.
          </p>
        </div>
      </div>

      {sessionNotice !== null && (
        <div className="alert-warning" role="status">
          {sessionNotice}
        </div>
      )}

      <ErrorBanner error={error} fallbackTitle="Error de autenticación" />

      <form onSubmit={handleSubmit} className="stack-form">
        <div className="form-field">
          <label htmlFor="login-email" className="field-label">
            Correo institucional
          </label>
          <input
            id="login-email"
            type="email"
            autoComplete="username"
            required
            className="input"
            placeholder="ejemplo: consulta@uneg.local"
            value={email}
            onChange={(event) => setEmail(event.target.value)}
          />
        </div>

        <div className="form-field">
          <label htmlFor="login-password" className="field-label">
            Contraseña
          </label>
          <input
            id="login-password"
            type="password"
            autoComplete="current-password"
            required
            className="input"
            placeholder="••••••••••••"
            value={password}
            onChange={(event) => setPassword(event.target.value)}
          />
        </div>

        <div className="actions-row">
          <button type="submit" className="btn-primary" disabled={submitting}>
            {submitting ? 'Verificando credenciales...' : 'Iniciar sesión'}
          </button>
        </div>
      </form>

      <div className="notice-privacy" role="note">
        <strong>Matriz de Roles RBAC:</strong>
        <ul className="compact-list">
          <li>
            <code>consulta</code>: Kardex individual por <code>cédula</code> (Art. 34), historial
            de rectificaciones <code>OB</code>, beneficios (<code>VIRTUAL</code>), competencias (
            <code>Multivaluado</code>) y exportación de actas.
          </li>
          <li>
            <code>operador_integracion</code>: todo lo anterior + sincronización ordenada de las 4
            fuentes, monitor de <code>ingesta_lotes</code>/<code>ingesta_eventos</code>, toggle{' '}
            <code>/api/v1/mock/config</code>, importación XML anti-XXE y reportes archivados.
          </li>
          <li>
            <code>admin</code>: acceso total incluyendo gestión de <code>sistemas_fuente</code>,{' '}
            <code>almacenamientos</code> (refs <code>.env</code>), usuarios y{' '}
            <code>auditoria_eventos</code>.
          </li>
        </ul>
      </div>
    </section>
  );
}
