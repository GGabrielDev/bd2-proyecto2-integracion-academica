import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useState,
  type ReactNode,
} from 'react';
import { fetchCurrentUser, loginRequest, logoutRequest } from '../../api/authApi';
import { ApiClientError, registerUnauthorizedListener } from '../../api/client';
import type { AuthenticatedUserProfile, RolUsuario } from '../../api/types';

export const ROLE_LABEL: Record<RolUsuario, string> = {
  consulta: 'Consulta Académica',
  operador_integracion: 'Operador de Integración',
  admin: 'Administrador',
};

interface AuthContextValue {
  readonly user: AuthenticatedUserProfile | null;
  readonly checkingSession: boolean;
  readonly sessionNotice: string | null;
  readonly clearSessionNotice: () => void;
  readonly login: (email: string, password: string) => Promise<AuthenticatedUserProfile>;
  readonly logout: () => Promise<void>;
  readonly refreshSession: () => Promise<void>;
  readonly hasAnyRole: (roles: readonly RolUsuario[]) => boolean;
}

const AuthContext = createContext<AuthContextValue | null>(null);

export function AuthProvider({ children }: { readonly children: ReactNode }) {
  const [user, setUser] = useState<AuthenticatedUserProfile | null>(null);
  const [checkingSession, setCheckingSession] = useState(true);
  const [sessionNotice, setSessionNotice] = useState<string | null>(null);

  const refreshSession = useCallback(async () => {
    setCheckingSession(true);
    try {
      const res = await fetchCurrentUser();
      setUser(res.authenticated ? res.user : null);
    } catch (error) {
      if (error instanceof ApiClientError && (error.status === 401 || error.status === 403)) {
        setUser(null);
      } else {
        setUser(null);
      }
    } finally {
      setCheckingSession(false);
    }
  }, []);

  useEffect(() => {
    void refreshSession();
  }, [refreshSession]);

  useEffect(() => {
    registerUnauthorizedListener(() => {
      setUser(null);
      setSessionNotice(
        'Tu sesión expiró o fue cerrada (HTTP 401). Inicia sesión nuevamente para continuar.',
      );
    });
    return () => registerUnauthorizedListener(null);
  }, []);

  const login = useCallback(async (email: string, password: string) => {
    const res = await loginRequest({ email: email.trim(), password });
    setUser(res.user);
    setSessionNotice(null);
    return res.user;
  }, []);

  const logout = useCallback(async () => {
    try {
      await logoutRequest();
    } finally {
      setUser(null);
      setSessionNotice(null);
    }
  }, []);

  const clearSessionNotice = useCallback(() => setSessionNotice(null), []);

  const hasAnyRole = useCallback(
    (roles: readonly RolUsuario[]): boolean => {
      if (!user) {
        return false;
      }
      return roles.includes(user.rol);
    },
    [user],
  );

  const value = useMemo<AuthContextValue>(
    () => ({
      user,
      checkingSession,
      sessionNotice,
      clearSessionNotice,
      login,
      logout,
      refreshSession,
      hasAnyRole,
    }),
    [user, checkingSession, sessionNotice, clearSessionNotice, login, logout, refreshSession, hasAnyRole],
  );

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export function useAuth(): AuthContextValue {
  const ctx = useContext(AuthContext);
  if (!ctx) {
    throw new Error('useAuth debe utilizarse dentro de <AuthProvider>.');
  }
  return ctx;
}
