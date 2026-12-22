import { useState, type FormEvent } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { ArrowRight } from 'lucide-react';
import { useAuth } from '../contexts/AuthContext';
import { ApiError, errorMessage, firstFieldErrors } from '../lib/errors';
import { Button, ErrorBanner, FormField, SelectInput, TextInput } from '../components/ui';
import { Brand } from '../components/Layout';

export function RegisterPage() {
  const { register } = useAuth();
  const navigate = useNavigate();
  const [form, setForm] = useState({ name: '', email: '', password: '', university: '', programme: '', yearOfStudy: '' });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [message, setMessage] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);

  const set = (key: keyof typeof form) => (value: string) => setForm((f) => ({ ...f, [key]: value }));

  const onSubmit = async (event: FormEvent) => {
    event.preventDefault();
    setErrors({});
    setMessage(null);
    const local: Record<string, string> = {};
    if (form.name.trim().length < 2) local.name = 'Enter your full name (at least 2 characters).';
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.email.trim())) local.email = 'Enter a valid email address.';
    if (form.password.length < 8) local.password = 'Use at least 8 characters for your password.';
    if (Object.keys(local).length) {
      setErrors(local);
      return;
    }
    setSubmitting(true);
    try {
      await register({
        name: form.name.trim(),
        email: form.email.trim(),
        password: form.password,
        university: form.university.trim() || null,
        programme: form.programme.trim() || null,
        yearOfStudy: form.yearOfStudy ? Number(form.yearOfStudy) : null,
      });
      navigate('/', { replace: true });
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
        <h1>Start preparing smarter today.</h1>
        <p className="auth-lead">Create your free student workspace. Add subjects, upload your notes, and build practice examinations that match your course.</p>
        <ul className="auth-points">
          <li>Keep every subject and document together</li>
          <li>Generate revision notes from your own material</li>
          <li>Practise under timed examination conditions</li>
          <li>Track your scores and see what to revise next</li>
        </ul>
      </section>

      <section className="auth-card-wrap">
        <div className="auth-card">
          <div className="auth-card-brand"><Brand /></div>
          <h2>Create your account</h2>
          <p className="muted">It takes less than a minute.</p>

          {message ? <ErrorBanner message={message} /> : null}

          <form onSubmit={onSubmit} noValidate className="form-stack">
            <FormField label="Full name" htmlFor="reg-name" error={errors.name}>
              <TextInput id="reg-name" autoComplete="name" value={form.name} onChange={(e) => set('name')(e.target.value)} invalid={Boolean(errors.name)} placeholder="e.g. Amina Juma" required />
            </FormField>
            <FormField label="Email address" htmlFor="reg-email" error={errors.email}>
              <TextInput id="reg-email" type="email" autoComplete="email" value={form.email} onChange={(e) => set('email')(e.target.value)} invalid={Boolean(errors.email)} placeholder="you@university.edu" required />
            </FormField>
            <FormField label="Password" htmlFor="reg-password" error={errors.password} hint="At least 8 characters.">
              <TextInput id="reg-password" type="password" autoComplete="new-password" value={form.password} onChange={(e) => set('password')(e.target.value)} invalid={Boolean(errors.password)} placeholder="Create a password" required />
            </FormField>
            <div className="form-row">
              <FormField label="University" htmlFor="reg-university" error={errors.university} optional>
                <TextInput id="reg-university" value={form.university} onChange={(e) => set('university')(e.target.value)} placeholder="e.g. University of Dar es Salaam" />
              </FormField>
              <FormField label="Programme" htmlFor="reg-programme" error={errors.programme} optional>
                <TextInput id="reg-programme" value={form.programme} onChange={(e) => set('programme')(e.target.value)} placeholder="e.g. Computer Science" />
              </FormField>
            </div>
            <FormField label="Year of study" htmlFor="reg-year" error={errors.yearOfStudy} optional>
              <SelectInput id="reg-year" value={form.yearOfStudy} onChange={(e) => set('yearOfStudy')(e.target.value)}>
                <option value="">Not specified</option>
                {[1, 2, 3, 4, 5, 6, 7].map((y) => <option key={y} value={y}>Year {y}</option>)}
              </SelectInput>
            </FormField>
            <Button type="submit" loading={submitting} icon={ArrowRight} className="btn-block">Create account</Button>
          </form>

          <p className="auth-switch">Already have an account? <Link to="/login">Sign in</Link></p>
        </div>
      </section>
    </div>
  );
}
