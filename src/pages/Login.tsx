import { useState, type FormEvent } from 'react';
import { Link, useLocation, useNavigate } from 'react-router-dom';
import { ArrowRight, BookOpenCheck, Laptop, ShieldCheck, Sparkles } from 'lucide-react';
import { useAuth } from '../contexts/AuthContext';
import { ApiError, errorMessage, firstFieldErrors } from '../lib/errors';
import { Button, ErrorBanner, FormField, TextInput } from '../components/ui';
import { Brand } from '../components/Layout';

export function LoginPage() {
  const { login } = useAuth();
  const navigate = useNavigate();
  const location = useLocation();
  const state = location.state as { from?: string; reason?: string } | null;
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [message, setMessage] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);

  const from = state?.from && !state.from.startsWith('/login') && !state.from.startsWith('/register') ? state.from : '/';
  const goNext = () => navigate(from, { replace: true });

  const onSubmit = async (event: FormEvent) => {
    event.preventDefault();
    setErrors({});
    setMessage(null);
    const local: Record<string, string> = {};
    if (!email.trim()) local.email = 'Enter your email address.';
    if (!password) local.password = 'Enter your password.';
    if (Object.keys(local).length) {
      setErrors(local);
      return;
    }
    setSubmitting(true);
    try {
      await login(email.trim(), password);
      goNext();
    } catch (err) {
      if (err instanceof ApiError) {
        setErrors(firstFieldErrors(err.errors));
        setMessage(err.message);
      } else {
        setMessage(errorMessage(err));
      }
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <div className="auth-page">
      <section className="auth-panel" aria-hidden="true">
        <Brand />
        <h1>Turn your lecture notes into exam-ready practice.</h1>
        <p className="auth-lead">Zimamoto helps university students organise subjects, store study material, and prepare with practice examinations and clear feedback.</p>
        <ul className="auth-points">
          <li><BookOpenCheck size={18} /> Organise subjects and study documents in one place</li>
          <li><Sparkles size={18} /> Generate revision notes and practice examinations</li>
          <li><Laptop size={18} /> Take timed examinations and review every answer</li>
          <li><ShieldCheck size={18} /> Your study data stays private to your account</li>
        </ul>
      </section>

      <section className="auth-card-wrap">
        <div className="auth-card">
          <div className="auth-card-brand"><Brand /></div>
          <h2>Welcome back</h2>
          <p className="muted">Sign in to continue your exam preparation.</p>

          {state?.reason === 'expired' ? (
            <div className="banner banner-info" role="status">Your session has ended. Sign in again to continue.</div>
          ) : null}
          {message ? <ErrorBanner message={message} /> : null}

          <form onSubmit={onSubmit} noValidate className="form-stack">
            <FormField label="Email address" htmlFor="login-email" error={errors.email}>
              <TextInput id="login-email" type="email" autoComplete="email" value={email} onChange={(e) => setEmail(e.target.value)} invalid={Boolean(errors.email)} placeholder="you@university.edu" required />
            </FormField>
            <FormField label="Password" htmlFor="login-password" error={errors.password}>
              <TextInput id="login-password" type="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} invalid={Boolean(errors.password)} placeholder="Your password" required />
            </FormField>
            <Button type="submit" loading={submitting} icon={ArrowRight} className="btn-block">Sign in</Button>
          </form>

          <p className="auth-switch">New to Zimamoto? <Link to="/register">Create an account</Link></p>
        </div>
      </section>
    </div>
  );
}
