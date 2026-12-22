import { useEffect, useState, type FormEvent } from 'react';
import { useAuth } from '../contexts/AuthContext';
import { useToast } from '../contexts/ToastContext';
import { ApiError, errorMessage, firstFieldErrors } from '../lib/errors';
import type { Subject, SubjectInput } from '../types';
import { Button, ErrorBanner, FormField, Modal, TextArea, TextInput } from './ui';

interface SubjectFormProps {
  open: boolean;
  initial: Subject | null;
  onClose: () => void;
  onSaved: (subject: Subject, created: boolean) => void;
}

/** Create or edit a subject. Shared by the subjects list and the subject workspace. */
export function SubjectFormModal({ open, initial, onClose, onSaved }: SubjectFormProps) {
  const { api } = useAuth();
  const toast = useToast();
  const [form, setForm] = useState<SubjectInput>({ name: '', code: '', description: '', academicYear: '' });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [message, setMessage] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (open) {
      setForm({
        name: initial?.name ?? '',
        code: initial?.code ?? '',
        description: initial?.description ?? '',
        academicYear: initial?.academicYear ?? '',
      });
      setErrors({});
      setMessage(null);
    }
  }, [open, initial]);

  const onSubmit = async (event: FormEvent) => {
    event.preventDefault();
    setErrors({});
    setMessage(null);
    const local: Record<string, string> = {};
    if (form.name.trim().length < 2) local.name = 'Subject name must be at least 2 characters.';
    if (Object.keys(local).length) {
      setErrors(local);
      return;
    }
    setSaving(true);
    try {
      const payload: SubjectInput = {
        name: form.name.trim(),
        code: form.code?.trim() || null,
        description: form.description?.trim() || null,
        academicYear: form.academicYear?.trim() || null,
      };
      const saved = initial ? await api.updateSubject(initial.id, payload) : await api.createSubject(payload);
      toast.success(initial ? 'Subject updated.' : 'Subject created.');
      onSaved(saved, !initial);
    } catch (err) {
      if (err instanceof ApiError) {
        setErrors(firstFieldErrors(err.errors));
        setMessage(err.message);
      } else {
        setMessage(errorMessage(err));
      }
    } finally {
      setSaving(false);
    }
  };

  return (
    <Modal
      open={open}
      title={initial ? 'Edit subject' : 'Create subject'}
      onClose={saving ? () => undefined : onClose}
      footer={(
        <>
          <Button variant="secondary" onClick={onClose} disabled={saving}>Cancel</Button>
          <Button type="submit" form="subject-form" loading={saving}>{initial ? 'Save changes' : 'Create subject'}</Button>
        </>
      )}
    >
      {message ? <ErrorBanner message={message} /> : null}
      <form id="subject-form" onSubmit={onSubmit} noValidate className="form-stack">
        <FormField label="Subject name" htmlFor="subject-name" error={errors.name}>
          <TextInput id="subject-name" value={form.name} onChange={(e) => setForm((f) => ({ ...f, name: e.target.value }))} invalid={Boolean(errors.name)} placeholder="e.g. Human Physiology" required maxLength={120} />
        </FormField>
        <div className="form-row">
          <FormField label="Subject code" htmlFor="subject-code" error={errors.code} optional>
            <TextInput id="subject-code" value={form.code ?? ''} onChange={(e) => setForm((f) => ({ ...f, code: e.target.value }))} invalid={Boolean(errors.code)} placeholder="e.g. HPL 101" maxLength={30} />
          </FormField>
          <FormField label="Academic year" htmlFor="subject-year" error={errors.academicYear} optional>
            <TextInput id="subject-year" value={form.academicYear ?? ''} onChange={(e) => setForm((f) => ({ ...f, academicYear: e.target.value }))} invalid={Boolean(errors.academicYear)} placeholder="e.g. Year 2, 2025/26" maxLength={30} />
          </FormField>
        </div>
        <FormField label="Description" htmlFor="subject-description" error={errors.description} optional>
          <TextArea id="subject-description" rows={3} value={form.description ?? ''} onChange={(e) => setForm((f) => ({ ...f, description: e.target.value }))} invalid={Boolean(errors.description)} placeholder="What does this subject cover?" maxLength={2000} />
        </FormField>
      </form>
    </Modal>
  );
}
