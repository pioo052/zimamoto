import { useEffect, useState } from 'react';
import { NavLink, Outlet, useLocation, useNavigate } from 'react-router-dom';
import {
  BookOpen, FileText, LayoutDashboard, LogOut, Menu, Moon, NotebookPen, Sparkles, Sun, Upload, UserRound, X,
} from 'lucide-react';
import { useAuth } from '../contexts/AuthContext';
import { useTheme } from '../contexts/ThemeContext';
import { initials } from '../lib/format';
import { Button } from './ui';

const NAV_ITEMS = [
  { to: '/', label: 'Dashboard', icon: LayoutDashboard, end: true },
  { to: '/subjects', label: 'Subjects', icon: BookOpen },
  { to: '/upload', label: 'Upload notes', icon: Upload },
  { to: '/generate', label: 'Generate exam', icon: Sparkles },
  { to: '/exams', label: 'My examinations', icon: FileText },
  { to: '/notes', label: 'Study notes', icon: NotebookPen },
  { to: '/profile', label: 'Profile', icon: UserRound },
];

/** Flame symbol: Fire Red outer flame, Flame Orange middle, Golden Amber core. */
export function BrandMark({ size = 30 }: { size?: number }) {
  return (
    <svg width={size} height={size} viewBox="0 0 32 32" aria-hidden="true" focusable="false">
      <path d="M16.6 2.2c1 4.2 5.6 6.6 7.6 10.6a9.9 9.9 0 0 1-17.5 4.8C5.1 12.7 9.6 10.3 11.2 5.6c.5 1.6 1.4 2.8 2.6 3.7.6-2.7 1.5-5.1 2.8-7.1Z" fill="var(--brand-red)" />
      <path d="M16.8 9.8c1.2 2.8 4.2 4.2 4.8 7.4a6 6 0 0 1-11.8 1.2c0-2.9 2-4.7 2.9-7.2 1 1 1.7 2.1 2.1 3.2.6-1.6 1.3-3.2 2-4.6Z" fill="var(--brand-orange)" />
      <path d="M16 19.2c1.3 1.3 2.3 2.3 2.3 4a3.6 3.6 0 0 1-7.2 0c0-1.7 1-2.7 1.9-4 .7.7 1.1 1.5 1.4 2.4.4-.9.9-1.7 1.6-2.4Z" fill="var(--brand-amber)" />
    </svg>
  );
}

export function Brand({ compact = false }: { compact?: boolean }) {
  return (
    <div className={`brand ${compact ? 'brand-compact' : ''}`}>
      <span className="brand-mark"><BrandMark /></span>
      {!compact ? (
        <span className="brand-text">
          <strong>Zimamoto</strong>
          <small>Study smarter, exam ready</small>
        </span>
      ) : (
        <strong className="sr-only">Zimamoto</strong>
      )}
    </div>
  );
}

export function Layout() {
  const { user, logout } = useAuth();
  const { theme, toggleTheme } = useTheme();
  const [navOpen, setNavOpen] = useState(false);
  const location = useLocation();
  const navigate = useNavigate();

  useEffect(() => {
    setNavOpen(false);
  }, [location.pathname]);

  useEffect(() => {
    if (!navOpen) return;
    const onKey = (event: KeyboardEvent) => {
      if (event.key === 'Escape') setNavOpen(false);
    };
    document.addEventListener('keydown', onKey);
    return () => document.removeEventListener('keydown', onKey);
  }, [navOpen]);

  const handleLogout = async () => {
    await logout();
    navigate('/login', { replace: true });
  };

  return (
    <div className="app-shell">
      <a className="skip-link" href="#main-content">Skip to main content</a>

      {navOpen ? <div className="nav-scrim" onClick={() => setNavOpen(false)} aria-hidden="true" /> : null}

      <aside className={`sidebar ${navOpen ? 'sidebar-open' : ''}`} aria-label="Main navigation">
        <div className="sidebar-head">
          <Brand />
          <button type="button" className="icon-btn sidebar-close" onClick={() => setNavOpen(false)} aria-label="Close navigation menu">
            <X size={18} aria-hidden="true" />
          </button>
        </div>

        <nav className="nav-list">
          {NAV_ITEMS.map(({ to, label, icon: Icon, end }) => (
            <NavLink key={to} to={to} end={end} className={({ isActive }) => `nav-link ${isActive ? 'nav-link-active' : ''}`}>
              <Icon size={18} aria-hidden="true" />
              <span>{label}</span>
            </NavLink>
          ))}
        </nav>

        <div className="sidebar-foot">
          <div className="user-chip">
            <span className="avatar" aria-hidden="true">{initials(user?.name ?? 'Student')}</span>
            <span className="user-chip-text">
              <strong>{user?.name ?? 'Student'}</strong>
              <small>{user?.email ?? ''}</small>
            </span>
          </div>
          <Button variant="ghost" size="sm" icon={LogOut} onClick={handleLogout} className="sidebar-logout">Sign out</Button>
        </div>
      </aside>

      <div className="app-main">
        <header className="topbar">
          <button type="button" className="icon-btn topbar-menu" onClick={() => setNavOpen(true)} aria-label="Open navigation menu" aria-expanded={navOpen}>
            <Menu size={20} aria-hidden="true" />
          </button>
          <div className="topbar-brand"><Brand compact /></div>
          <div className="topbar-right">
            <button
              type="button"
              className="icon-btn"
              onClick={toggleTheme}
              aria-label={theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode'}
              title={theme === 'dark' ? 'Light mode' : 'Dark mode'}
            >
              {theme === 'dark' ? <Sun size={18} aria-hidden="true" /> : <Moon size={18} aria-hidden="true" />}
            </button>
          </div>
        </header>

        <main id="main-content" className="content" tabIndex={-1}>
          <Outlet />
        </main>
      </div>
    </div>
  );
}
