import { useState } from 'react';
import { Link } from 'react-router-dom';
import { Eye, NotebookPen, Trash2 } from 'lucide-react';
import { useAuth } from '../contexts/AuthContext';
import { useToast } from '../contexts/ToastContext';
import { useAsync } from '../lib/useAsync';
import { errorMessage } from '../lib/errors';
import { formatDateTime, pluralize } from '../lib/format';
import type { StudyNote } from '../types';
import { Badge, Button, ConfirmDialog, EmptyState, ErrorBanner, PageHeader, PageLoader } from '../components/ui';
import { NoteViewModal } from '../components/NoteView';

export function NotesPage() {
  const { api } = useAuth();
  const toast = useToast();
  const { data, loading, error, reload, setData } = useAsync(() => api.listNotes(), [api]);
  const [viewNote, setViewNote] = useState<StudyNote | null>(null);
  const [deleting, setDeleting] = useState<StudyNote | null>(null);
  const [deleteBusy, setDeleteBusy] = useState(false);

  const confirmDelete = async () => {
    if (!deleting) return;
    setDeleteBusy(true);
    try {
      await api.deleteNote(deleting.id);
      setData((list) => (list ?? []).filter((n) => n.id !== deleting.id));
      toast.success('Study notes deleted.');
      setDeleting(null);
    } catch (err) {
      toast.error(errorMessage(err));
      setDeleting(null);
    } finally {
      setDeleteBusy(false);
    }
  };

  const notes = data ?? [];

  return (
    <div className="page-stack">
      <PageHeader
        title="Study notes"
        description="Simplified revision notes generated from your uploaded study material. Generate new notes from any subject workspace."
        actions={<Link to="/subjects" className="btn btn-secondary btn-md">Go to subjects</Link>}
      />

      {error ? <ErrorBanner message={error} onRetry={reload} /> : null}

      {loading && !data ? (
        <PageLoader label="Loading study notes…" />
      ) : notes.length === 0 ? (
        <div className="card">
          <EmptyState
            icon={NotebookPen}
            title="No study notes yet"
            description="Open a subject, select a few readable documents, and generate simplified notes with definitions, highlights and revision points."
            action={<Link to="/subjects" className="btn btn-primary btn-md">Open subjects</Link>}
          />
        </div>
      ) : (
        <>
          <div className="card-grid">
            {notes.map((note) => (
              <article key={note.id} className="card note-card">
                <div className="chip-row">
                  <Badge tone="info">Gemini AI</Badge>
                  {note.subjectName ? <Link to={`/subjects/${note.subjectId}`} className="badge badge-neutral">{note.subjectName}</Link> : null}
                </div>
                <h2 className="note-title">{note.title}</h2>
                <p className="note-summary">{note.summary}</p>
                <p className="muted small">{formatDateTime(note.createdAt)} · {pluralize(note.sections.length, 'section')} · {pluralize(note.keyTerms.length, 'key term')}</p>
                <div className="subject-card-foot">
                  <Button variant="secondary" size="sm" icon={Eye} onClick={() => setViewNote(note)}>View notes</Button>
                  <button type="button" className="icon-btn icon-btn-danger" onClick={() => setDeleting(note)} aria-label={`Delete ${note.title}`} title="Delete"><Trash2 size={16} aria-hidden="true" /></button>
                </div>
              </article>
            ))}
          </div>
          <p className="muted small">{pluralize(notes.length, 'study note set')}.</p>
        </>
      )}

      <NoteViewModal note={viewNote} onClose={() => setViewNote(null)} />

      <ConfirmDialog open={deleting !== null} title="Delete study notes?" message={deleting ? `Delete "${deleting.title}"?` : ''} confirmLabel="Delete notes" loading={deleteBusy} onConfirm={confirmDelete} onCancel={() => setDeleting(null)} />
    </div>
  );
}
