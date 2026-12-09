import type { ReactNode } from 'react';
import type { RolUsuario } from '../../api/types';
import { ROLE_LABEL, useAuth } from './AuthContext';
import { LoginPage } from './LoginPage';

interface RbacGuardProps {
  readonly allowedRoles: readonly RolUsuario[];
  readonly sectionName: string;
  readonly children: ReactNode;
}

/**
 * Protege vistas autenticadas manejando limpiamente estados 401 (sin sesión)
 * y 403 (rol insuficiente según matriz RBAC UNEG).
 */
export function RbacGuard({ allowedRoles, sectionName, children }: RbacGuardProps) {
  const { user, checkingSession, hasAnyRole } = useAuth();

  if (checkingSession) {
    return (
      <section className="card">
        <p className="section-desc">Verificando sesión RBAC activa...</p>
      </section>
    );
  }

  if (!user) {
    return (
      <div>
        <div className="alert-warning" role="alert">
          <strong>HTTP 401 · Autenticación requerida:</strong> Debes iniciar sesión para acceder
          a <strong>{sectionName}</strong>.
        </div>
        <LoginPage />
      </div>
    );
  }

  if (!hasAnyRole(allowedRoles)) {
    return (
      <section className="card" aria-labelledby="rbac-denied-title">
        <div className="alert-error" role="alert">
          <h2 id="rbac-denied-title" style={{ margin: '0 0 0.4rem', fontSize: '1.1rem' }}>
            HTTP 403 · Acceso Denegado por RBAC
          </h2>
          <p style={{ margin: 0 }}>
            Tu rol actual es <strong>{ROLE_LABEL[user.rol]}</strong> (<code>{user.rol}</code>),
            pero la sección <strong>{sectionName}</strong> requiere uno de los siguientes roles:{' '}
            {allowedRoles.map((r) => (
              <code key={r} style={{ marginRight: '0.4rem' }}>
                {r}
              </code>
            ))}
            .
          </p>
        </div>
      </section>
    );
  }

  return <>{children}</>;
}
