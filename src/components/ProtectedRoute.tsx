import { Navigate, useLocation } from 'react-router-dom';
import type { ReactNode } from 'react';
import { useAuth } from '../contexts/AuthContext';
import { Brand } from './Layout';
import { PageLoader } from './ui';

export function ProtectedRoute({ children }: { children: ReactNode }) {
  const { user, initializing, sessionExpired } = useAuth();
  const location = useLocation();

  if (initializing) {
    return (
      <div className="auth-loading">
        <Brand />
        <PageLoader label="Restoring your session…" />
      </div>
    );
  }
  if (!user) {
    const reason = sessionExpired ? 'expired' : null;
    return <Navigate to="/login" replace state={{ from: location.pathname + location.search, reason }} />;
  }
  return <>{children}</>;
}

export function GuestOnly({ children }: { children: ReactNode }) {
  const { user, initializing } = useAuth();
  if (initializing) {
    return (
      <div className="auth-loading">
        <Brand />
        <PageLoader label="Checking your session…" />
      </div>
    );
  }
  if (user) return <Navigate to="/" replace />;
  return <>{children}</>;
}
