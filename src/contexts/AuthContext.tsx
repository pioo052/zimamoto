import { createContext, useCallback, useContext, useEffect, useMemo, useState, type ReactNode } from 'react';
import type { RegisterInput, User, ZimamotoApi } from '../types';
import { isNetworkError } from '../lib/errors';
import { HttpApi } from '../lib/httpApi';

const TOKEN_KEY = 'zimamoto.token';

interface Session {
  token: string | null;
  user: User | null;
}

interface AuthContextValue {
  user: User | null;
  api: ZimamotoApi;
  initializing: boolean;
  sessionExpired: boolean;
  login: (email: string, password: string) => Promise<void>;
  register: (input: RegisterInput) => Promise<void>;
  logout: () => Promise<void>;
  updateUser: (user: User) => void;
}

const AuthContext = createContext<AuthContextValue | null>(null);

function readStoredToken(): string | null {
  try {
    return localStorage.getItem(TOKEN_KEY);
  } catch {
    return null;
  }
}

function storeToken(token: string | null): void {
  try {
    if (token) localStorage.setItem(TOKEN_KEY, token);
    else localStorage.removeItem(TOKEN_KEY);
  } catch {
    // ignore storage failures
  }
}

export function AuthProvider({ children }: { children: ReactNode }) {
  const [session, setSession] = useState<Session>(() => ({ token: readStoredToken(), user: null }));
  const [initializing, setInitializing] = useState(true);
  const [sessionExpired, setSessionExpired] = useState(false);

  const api = useMemo<ZimamotoApi>(() => new HttpApi(session.token), [session.token]);

  // Restore the signed-in user on first load.
  useEffect(() => {
    let cancelled = false;
    (async () => {
      if (session.token) {
        try {
          const user = await new HttpApi(session.token).me();
          if (!cancelled) setSession((s) => ({ ...s, user }));
        } catch (error) {
          if (!cancelled) {
            if (isNetworkError(error)) {
              setSession((s) => ({ ...s, user: null }));
            } else {
              storeToken(null);
              setSession({ token: null, user: null });
              setSessionExpired(true);
            }
          }
        }
      }
      if (!cancelled) setInitializing(false);
    })();
    return () => { cancelled = true; };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Listen for sign-outs in other tabs (token removed).
  useEffect(() => {
    const onStorage = (event: StorageEvent) => {
      if (event.key === TOKEN_KEY && event.newValue === null && session.token) {
        setSession({ token: null, user: null });
      }
    };
    window.addEventListener('storage', onStorage);
    return () => window.removeEventListener('storage', onStorage);
  }, [session.token]);

  const login = useCallback(async (email: string, password: string) => {
    const result = await new HttpApi(null).login({ email, password });
    storeToken(result.token);
    setSession({ token: result.token, user: result.user });
    setSessionExpired(false);
  }, []);

  const register = useCallback(async (input: RegisterInput) => {
    const result = await new HttpApi(null).register(input);
    storeToken(result.token);
    setSession({ token: result.token, user: result.user });
    setSessionExpired(false);
  }, []);

  const logout = useCallback(async () => {
    try {
      await api.logout();
    } catch {
      // Local sign-out must still work if the server is unreachable.
    }
    storeToken(null);
    setSession({ token: null, user: null });
  }, [api]);

  const updateUser = useCallback((user: User) => {
    setSession((s) => ({ ...s, user }));
  }, []);

  const value = useMemo<AuthContextValue>(() => ({
    user: session.user, api, initializing, sessionExpired,
    login, register, logout, updateUser,
  }), [session, api, initializing, sessionExpired, login, register, logout, updateUser]);

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export function useAuth(): AuthContextValue {
  const ctx = useContext(AuthContext);
  if (!ctx) throw new Error('useAuth must be used inside AuthProvider');
  return ctx;
}
