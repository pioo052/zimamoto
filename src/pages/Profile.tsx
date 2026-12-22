import { useState, type FormEvent } from 'react';
import { useNavigate } from 'react-router-dom';
import { KeyRound, LogOut, MonitorSmartphone, Moon, Save, ShieldCheck, Sun, UserRound } from 'lucide-react';
import { useAuth } from '../contexts/AuthContext';
import { useTheme } from '../contexts/ThemeContext';
import { useToast } from '../contexts/ToastContext';
import { ApiError, errorMessage, firstFieldErrors } from '../lib/errors';
import { formatDate } from '../lib/format';
import type { ProfileInput } from '../types';
import { Button, ErrorBanner, FormField, PageHeader, SelectInput, TextInput } from '../components/ui';

export function ProfilePage() {
  const { api, user, updateUser, logout } = useAuth();
  const { theme, toggleTheme } = useTheme();
  const toast = useToast();
  const navigate = useNavigate();

  const [profile, setProfile] = useState({
    name: user?.name ?? '', email: user?.email ?? '', university: user?.university ?? '', programme: user?.programme ?? '',
    yearOfStudy: user?.yearOfStudy ? String(user.yearOfStudy) : '',
  });
  const [profileErrors, setProfileErrors] = useState<Record<string, string>>({});
  const [profileMessage, setProfileMessage] = useState<string | null>(null);
  const [profileSaving, setProfileSaving] = useState(false);

  const [passwords, setPasswords] = useState({ currentPassword: '', password: '', passwordConfirmation: '' });
  const [passwordErrors, setPasswordErrors] = useState<Record<string, string>>({});
  const [passwordMessage, setPasswordMessage] = useState<string | null>(null);
  const [passwordSaving, setPasswordSaving] = useState(false);
  const [passwordInfo, setPasswordInfo] = useState<string | null>(null);

  const saveProfile = async (event: FormEvent) => {
    event.preventDefault();
    setProfileErrors({});
    setProfileMessage(null);
    const local: Record<string, string> = {};
    if (profile.name.trim().length < 2) local.name = 'Name must be at least 2 characters.';
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(profile.email.trim())) local.email = 'Enter a valid email address.';
    if (profile.yearOfStudy && (Number(profile.yearOfStudy) < 1 || Number(profile.yearOfStudy) > 10)) local.yearOfStudy = 'Choose a year between 1 and 10.';
    setProfileErrors(local);
    if (Object.keys(local).length) return;
    setProfileSaving(true);
    try {
      const payload: ProfileInput = {
        name: profile.name.trim(), email: profile.email.trim(), university: profile.university.trim() || null,
        programme: profile.programme.trim() || null, yearOfStudy: profile.yearOfStudy ? Number(profile.yearOfStudy) : null,
      };
      const updated = await api.updateProfile(payload);
      updateUser(updated);
      toast.success('Profile updated.');
    } catch (err) {
      if (err instanceof ApiError) {
        setProfileErrors(firstFieldErrors(err.errors));
        setProfileMessage(err.message);
      } else {
        setProfileMessage(errorMessage(err));
      }
    } finally {
      setProfileSaving(false);
    }
  };

  const savePassword = async (event: FormEvent) => {
    event.preventDefault();
    setPasswordErrors({});
    setPasswordMessage(null);
    setPasswordInfo(null);
    const local: Record<string, string> = {};
    if (!passwords.currentPassword) local.currentPassword = 'Enter your current password.';
    if (passwords.password.length < 8) local.password = 'New password must be at least 8 characters.';
    if (passwords.password !== passwords.passwordConfirmation) local.passwordConfirmation = 'The new password and confirmation do not match.';
    setPasswordErrors(local);
    if (Object.keys(local).length) return;
    setPasswordSaving(true);
    try {
      const res = await api.changePassword(passwords);
      setPasswordInfo(res.message);
      setPasswords({ currentPassword: '', password: '', passwordConfirmation: '' });
      toast.success('Password updated.');
    } catch (err) {
      if (err instanceof ApiError) {
        setPasswordErrors(firstFieldErrors(err.errors));
        setPasswordMessage(err.message);
      } else {
        setPasswordMessage(errorMessage(err));
      }
    } finally {
      setPasswordSaving(false);
    }
  };

  const handleLogout = async () => {
    await logout();
    navigate('/login', { replace: true });
  };

  return (
    <div className="page-stack">
      <PageHeader title="Profile and settings" description="Manage your account details, password and appearance." />

      <div className="profile-grid">
        <section className="card">
          <div className="card-head"><h2><UserRound size={18} aria-hidden="true" /> Profile information</h2></div>
          {profileMessage ? <ErrorBanner message={profileMessage} /> : null}
          <form onSubmit={saveProfile} noValidate className="form-stack">
            <FormField label="Full name" htmlFor="profile-name" error={profileErrors.name}>
              <TextInput id="profile-name" autoComplete="name" value={profile.name} onChange={(e) => setProfile((p) => ({ ...p, name: e.target.value }))} invalid={Boolean(profileErrors.name)} required maxLength={120} />
            </FormField>
            <FormField label="Email address" htmlFor="profile-email" error={profileErrors.email}>
              <TextInput id="profile-email" type="email" autoComplete="email" value={profile.email} onChange={(e) => setProfile((p) => ({ ...p, email: e.target.value }))} invalid={Boolean(profileErrors.email)} required maxLength={190} />
            </FormField>
            <div className="form-row">
              <FormField label="University" htmlFor="profile-university" error={profileErrors.university} optional>
                <TextInput id="profile-university" value={profile.university} onChange={(e) => setProfile((p) => ({ ...p, university: e.target.value }))} maxLength={160} />
              </FormField>
              <FormField label="Programme" htmlFor="profile-programme" error={profileErrors.programme} optional>
                <TextInput id="profile-programme" value={profile.programme} onChange={(e) => setProfile((p) => ({ ...p, programme: e.target.value }))} maxLength={160} />
              </FormField>
            </div>
            <FormField label="Year of study" htmlFor="profile-year" error={profileErrors.yearOfStudy} optional>
              <SelectInput id="profile-year" value={profile.yearOfStudy} onChange={(e) => setProfile((p) => ({ ...p, yearOfStudy: e.target.value }))}>
                <option value="">Not specified</option>
                {[1, 2, 3, 4, 5, 6, 7].map((y) => <option key={y} value={y}>Year {y}</option>)}
              </SelectInput>
            </FormField>
            <div className="form-actions">
              <Button type="submit" icon={Save} loading={profileSaving}>Save profile</Button>
            </div>
          </form>
        </section>

        <div className="page-stack">
          <section className="card">
            <div className="card-head"><h2><KeyRound size={18} aria-hidden="true" /> Change password</h2></div>
            {passwordMessage ? <ErrorBanner message={passwordMessage} /> : null}
            {passwordInfo ? <div className="banner banner-success" role="status"><ShieldCheck size={18} aria-hidden="true" /><div className="banner-body"><p>{passwordInfo}</p></div></div> : null}
            <form onSubmit={savePassword} noValidate className="form-stack">
              <FormField label="Current password" htmlFor="pw-current" error={passwordErrors.currentPassword}>
                <TextInput id="pw-current" type="password" autoComplete="current-password" value={passwords.currentPassword} onChange={(e) => setPasswords((p) => ({ ...p, currentPassword: e.target.value }))} invalid={Boolean(passwordErrors.currentPassword)} />
              </FormField>
              <FormField label="New password" htmlFor="pw-new" error={passwordErrors.password} hint="At least 8 characters. Other sessions will be signed out.">
                <TextInput id="pw-new" type="password" autoComplete="new-password" value={passwords.password} onChange={(e) => setPasswords((p) => ({ ...p, password: e.target.value }))} invalid={Boolean(passwordErrors.password)} />
              </FormField>
              <FormField label="Confirm new password" htmlFor="pw-confirm" error={passwordErrors.passwordConfirmation}>
                <TextInput id="pw-confirm" type="password" autoComplete="new-password" value={passwords.passwordConfirmation} onChange={(e) => setPasswords((p) => ({ ...p, passwordConfirmation: e.target.value }))} invalid={Boolean(passwordErrors.passwordConfirmation)} />
              </FormField>
              <div className="form-actions">
                <Button type="submit" variant="secondary" icon={KeyRound} loading={passwordSaving}>Update password</Button>
              </div>
            </form>
          </section>

          <section className="card">
            <div className="card-head"><h2><MonitorSmartphone size={18} aria-hidden="true" /> Appearance and session</h2></div>
            <div className="pref-row">
              <div>
                <strong>Theme</strong>
                <p className="muted small">Currently using {theme} mode. Your choice is saved in this browser.</p>
              </div>
              <Button variant="secondary" size="sm" icon={theme === 'dark' ? Sun : Moon} onClick={toggleTheme}>{theme === 'dark' ? 'Use light mode' : 'Use dark mode'}</Button>
            </div>
            <div className="pref-row">
              <div>
                <strong>Session</strong>
                <p className="muted small">{user?.email} · joined {formatDate(user?.createdAt)}</p>
              </div>
              <Button variant="secondary" size="sm" icon={LogOut} onClick={handleLogout}>Sign out</Button>
            </div>
          </section>
        </div>
      </div>
    </div>
  );
}
