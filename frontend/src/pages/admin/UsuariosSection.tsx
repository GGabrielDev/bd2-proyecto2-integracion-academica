import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { createUsuario, fetchUsuarios, updateUsuario } from '../../api/adminApi';
import type { RolUsuario, UsuarioAdminItem } from '../../api/types';
import { ErrorBanner } from '../auth/ErrorBanner';

export function UsuariosSection() {
  const [rolFiltro, setRolFiltro] = useState('');
  const [items, setItems] = useState<readonly UsuarioAdminItem[]>([]);
  const [loading, setLoading] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<unknown>(null);
  const [successMessage, setSuccessMessage] = useState<string | null>(null);

  // Crear usuario
  const [nombre, setNombre] = useState('');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [rol, setRol] = useState<RolUsuario>('consulta');
  const [activo, setActivo] = useState(true);

  const loadUsers = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await fetchUsuarios({ limit: 50, rol: rolFiltro || undefined });
      setItems(res.items);
    } catch (err) {
      setError(err);
    } finally {
      setLoading(false);
    }
  }, [rolFiltro]);

  useEffect(() => {
    void loadUsers();
  }, [loadUsers]);

  async function handleCreateSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setSaving(true);
    setError(null);
    setSuccessMessage(null);
    try {
      const res = await createUsuario({
        nombre: nombre.trim(),
        email: email.trim(),
        password,
        rol,
        activo,
      });
      setSuccessMessage(`Usuario "${res.email}" (${res.rol}) creado con hash Argon2id.`);
      setNombre('');
      setEmail('');
      setPassword('');
      await loadUsers();
    } catch (err) {
      setError(err);
    } finally {
      setSaving(false);
    }
  }

  async function handleToggleActive(user: UsuarioAdminItem) {
    setError(null);
    setSuccessMessage(null);
    try {
      await updateUsuario(user.id, {
        nombre: user.nombre,
        rol: user.rol,
        activo: !Boolean(user.activo),
      });
      setSuccessMessage(`Estado actualizado para "${user.email}".`);
      await loadUsers();
    } catch (err) {
      setError(err);
    }
  }

  async function handleChangeRole(user: UsuarioAdminItem, nextRole: RolUsuario) {
    setError(null);
    setSuccessMessage(null);
    try {
      await updateUsuario(user.id, {
        nombre: user.nombre,
        rol: nextRole,
        activo: Boolean(user.activo),
      });
      setSuccessMessage(`Rol de "${user.email}" actualizado a ${nextRole}.`);
      await loadUsers();
    } catch (err) {
      setError(err);
    }
  }

  return (
    <div>
      <section className="card" aria-labelledby="users-list-title">
        <div className="section-header">
          <div>
            <h2 id="users-list-title" className="section-title">
              Usuarios RBAC (<code>usuarios</code>)
            </h2>
            <p className="section-desc">
              Gestión de cuentas con hashing <code>PASSWORD_ARGON2ID</code> y roles{' '}
              <code>consulta</code>, <code>operador_integracion</code>, <code>admin</code>.
            </p>
          </div>
          <div className="actions-row">
            <select
              className="select"
              style={{ width: '220px' }}
              aria-label="Filtrar usuarios por rol"
              value={rolFiltro}
              onChange={(e) => setRolFiltro(e.target.value)}
            >
              <option value="">Todos los roles</option>
              <option value="consulta">consulta</option>
              <option value="operador_integracion">operador_integracion</option>
              <option value="admin">admin</option>
            </select>
            <button
              type="button"
              className="btn-secondary"
              disabled={loading}
              onClick={() => void loadUsers()}
            >
              Refrescar
            </button>
          </div>
        </div>

        <ErrorBanner error={error} fallbackTitle="Error en gestión de usuarios" />

        {successMessage && (
          <div className="alert-success" role="status">
            {successMessage}
          </div>
        )}

        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>ID</th>
                <th>Nombre / Correo</th>
                <th>Rol RBAC</th>
                <th>Estado</th>
                <th>Actualizado</th>
                <th>Acciones</th>
              </tr>
            </thead>
            <tbody>
              {items.map((u) => (
                <tr key={u.id}>
                  <td>#{u.id}</td>
                  <td>
                    <strong>{u.nombre}</strong>
                    <div className="section-desc">{u.email}</div>
                  </td>
                  <td>
                    <select
                      className="select"
                      aria-label={`Cambiar rol de ${u.email}`}
                      value={u.rol}
                      onChange={(e) => void handleChangeRole(u, e.target.value as RolUsuario)}
                    >
                      <option value="consulta">consulta</option>
                      <option value="operador_integracion">operador_integracion</option>
                      <option value="admin">admin</option>
                    </select>
                  </td>
                  <td>
                    <span className={`badge ${u.activo ? 'badge-api' : 'badge-neutral'}`}>
                      {u.activo ? 'Activo' : 'Inactivo'}
                    </span>
                  </td>
                  <td>{u.actualizado_en}</td>
                  <td>
                    <button
                      type="button"
                      className="btn-chip"
                      onClick={() => void handleToggleActive(u)}
                    >
                      {u.activo ? 'Desactivar' : 'Activar'}
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </section>

      <section className="card" aria-labelledby="users-create-title">
        <h3 id="users-create-title" className="section-title" style={{ fontSize: '1.08rem' }}>
          Crear Nuevo Usuario RBAC
        </h3>
        <form onSubmit={handleCreateSubmit} className="stack-form" style={{ marginTop: '0.9rem' }}>
          <div className="grid-2">
            <div className="form-field">
              <label className="field-label" htmlFor="new-user-name">
                Nombre completo
              </label>
              <input
                id="new-user-name"
                className="input"
                required
                value={nombre}
                onChange={(e) => setNombre(e.target.value)}
              />
            </div>
            <div className="form-field">
              <label className="field-label" htmlFor="new-user-email">
                Correo institucional
              </label>
              <input
                id="new-user-email"
                type="email"
                className="input"
                required
                value={email}
                onChange={(e) => setEmail(e.target.value)}
              />
            </div>
            <div className="form-field">
              <label className="field-label" htmlFor="new-user-pass">
                Contraseña inicial
              </label>
              <input
                id="new-user-pass"
                type="password"
                className="input"
                required
                minLength={8}
                value={password}
                onChange={(e) => setPassword(e.target.value)}
              />
            </div>
            <div className="form-field">
              <label className="field-label" htmlFor="new-user-rol">
                Rol RBAC
              </label>
              <select
                id="new-user-rol"
                className="select"
                value={rol}
                onChange={(e) => setRol(e.target.value as RolUsuario)}
              >
                <option value="consulta">consulta</option>
                <option value="operador_integracion">operador_integracion</option>
                <option value="admin">admin</option>
              </select>
            </div>
          </div>

          <label style={{ display: 'flex', alignItems: 'center', gap: '0.5rem' }}>
            <input
              type="checkbox"
              checked={activo}
              onChange={(e) => setActivo(e.target.checked)}
            />
            Usuario activo
          </label>

          <div>
            <button type="submit" className="btn-primary" disabled={saving}>
              {saving ? 'Creando...' : 'Crear Usuario'}
            </button>
          </div>
        </form>
      </section>
    </div>
  );
}
