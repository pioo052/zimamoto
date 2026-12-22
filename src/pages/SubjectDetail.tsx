import { useCallback, useEffect, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import {
  Archive, ArchiveRestore, ArrowLeft, BookOpen, Eye, FileText, NotebookPen, Pencil, Plus, Sparkles, Trash2, Upload,
} from 'lucide-react';
import { useAuth } from '../contexts/AuthContext';
import { useToast } from '../contexts/ToastContext';
import { useAsync } from '../lib/useAsync';
import { ApiError, errorMessage } from '../lib/errors';
import { formatDateTime, formatPercent, pluralize, truncate } from '../lib/format';
import type { StudyDocument, StudyNote } from '../types';
import { Badge, Button, ConfirmDialog, EmptyState, ErrorBanner, Modal, PageHeader, PageLoader, StatCard } from '../components/ui';
import { DocumentStatusBadge, ExamStatusBadge, GenerationBadge } from '../components/status';
import { NoteViewModal } from '../components/NoteView';
import { SubjectFormModal } from '../components/SubjectFormModal';

export function SubjectDetailPage() {
  const { id } = useParams();
  const subjectId = Number(id);
  const { api } = useAuth();
  const toast = useToast();
  const navigate = useNavigate();

  const { data: subject, loading, error, reload, setData } = useAsync(async () => {
    if (!Number.isInteger(subjectId) || subjectId <= 0) throw new ApiError(404, 'Subject not found.');
    return api.getSubject(subjectId);
  }, [api, subjectId]);

  const [editOpen, setEditOpen] = useState(false);
  const [deleteOpen, setDeleteOpen] = useState(false);
  const [deleteLoading, setDeleteLoading] = useState(false);
  const [busy, setBusy] = useState(false);

  const [previewDoc, setPreviewDoc] = useState<StudyDocument | null>(null);
  const [previewLoading, setPreviewLoading] = useState(false);
  const [deletingDoc, setDeletingDoc] = useState<StudyDocument | null>(null);
  const [docBusy, setDocBusy] = useState(false);

  const [notes, setNotes] = useState<StudyNote[]>([]);
  const [selectedDocs, setSelectedDocs] = useState<number[]>([]);
  const [noteLoading, setNoteLoading] = useState(false);
  const [noteError, setNoteError] = useState<string | null>(null);
  const [viewNote, setViewNote] = useState<StudyNote | null>(null);
  const [deletingNote, setDeletingNote] = useState<StudyNote | null>(null);

  const loadNotes = useCallback(async () => {
    try {
      setNotes(await api.listNotes({ subjectId }));
    } catch {
      // The notes list is optional on this page; generation still works.
    }
  }, [api, subjectId]);

  useEffect(() => {
    if (Number.isInteger(subjectId) && subjectId > 0) void loadNotes();
  }, [loadNotes, subjectId]);

  if (loading && !subject) return <PageLoader label="Loading subject…" />;
  if (error && !subject) {
    return (
      <div className="page-stack">
        <ErrorBanner message={error} onRetry={reload} />
        <Link to="/subjects" className="btn btn-secondary btn-md"><ArrowLeft size={16} aria-hidden="true" /><span>Back to subjects</span></Link>
      </div>
    );
  }
  if (!subject) return null;

  const openEdit = () => setEditOpen(true);

  const toggleArchive = async () => {
    setBusy(true);
    try {
      const updated = subject.archived ? await api.restoreSubject(subject.id) : await api.archiveSubject(subject.id);
      setData((current) => (current ? { ...current, ...updated } : current));
      toast.success(updated.archived ? 'Subject archived.' : 'Subject restored.');
    } catch (err) {
      toast.error(errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  const confirmDeleteSubject = async () => {
    setDeleteLoading(true);
    try {
      await api.deleteSubject(subject.id);
      toast.success('Subject deleted.');
      navigate('/subjects', { replace: true });
    } catch (err) {
      toast.error(errorMessage(err));
      setDeleteOpen(false);
      reload();
    } finally {
      setDeleteLoading(false);
    }
  };

  const openPreview = async (doc: StudyDocument) => {
    setPreviewDoc(doc);
    if (doc.extractedText !== undefined) return;
    setPreviewLoading(true);
    try {
      const full = await api.getDocument(doc.id);
      setPreviewDoc(full);
    } catch (err) {
      toast.error(errorMessage(err));
    } finally {
      setPreviewLoading(false);
    }
  };

  const confirmDeleteDoc = async () => {
    if (!deletingDoc) return;
    setDocBusy(true);
    try {
      await api.deleteDocument(deletingDoc.id);
      toast.success('Document deleted.');
      setDeletingDoc(null);
      setSelectedDocs((ids) => ids.filter((x) => x !== deletingDoc.id));
      reload();
    } catch (err) {
      toast.error(errorMessage(err));
      setDeletingDoc(null);
    } finally {
      setDocBusy(false);
    }
  };

  const usableDocs = subject.recentDocuments.filter((d) => d.status !== 'failed' && d.charCount > 0);
  const toggleDocSelection = (docId: number) => {
    setSelectedDocs((ids) => (ids.includes(docId) ? ids.filter((x) => x !== docId) : [...ids, docId]));
  };

  const generateNotes = async () => {
    if (selectedDocs.length === 0) {
      setNoteError('Select at least one readable document first.');
      return;
    }
    setNoteError(null);
    setNoteLoading(true);
    try {
      const note = await api.generateNotes({ subjectId: subject.id, documentIds: selectedDocs });
      setNotes((list) => [note, ...list]);
      setViewNote(note);
      toast.success('Study notes generated with Gemini.');
    } catch (err) {
      setNoteError(errorMessage(err));
    } finally {
      setNoteLoading(false);
    }
  };

  const confirmDeleteNote = async () => {
    if (!deletingNote) return;
    try {
      await api.deleteNote(deletingNote.id);
      setNotes((list) => list.filter((n) => n.id !== deletingNote.id));
      toast.success('Study notes deleted.');
    } catch (err) {
      toast.error(errorMessage(err));
    } finally {
      setDeletingNote(null);
    }
  };

  // Keep generation selection in sync with the documents currently shown.
  const validSelection = selectedDocs.filter((docId) => usableDocs.some((d) => d.id === docId));

  return (
    <div className="page-stack">
      <Link to="/subjects" className="back-link"><ArrowLeft size={16} aria-hidden="true" /> All subjects</Link>

      <PageHeader
        title={subject.name}
        description={(
          <span className="chip-row">
            {subject.code ? <Badge tone="info">{subject.code}</Badge> : null}
            {subject.academicYear ? <Badge tone="neutral">{subject.academicYear}</Badge> : null}
            {subject.archived ? <Badge tone="warning">Archived</Badge> : null}
            <span className="muted small">Created {formatDateTime(subject.createdAt)}</span>
          </span>
        )}
        actions={(
          <>
            <Link to={`/upload?subjectId=${subject.id}`} className="btn btn-secondary btn-md"><Upload size={16} aria-hidden="true" /><span>Add notes</span></Link>
            <Link to={`/generate?subjectId=${subject.id}`} className="btn btn-primary btn-md"><Sparkles size={16} aria-hidden="true" /><span>Generate exam</span></Link>
          </>
        )}
      />

      {subject.description ? <p className="lead-text">{subject.description}</p> : null}

      <section className="stat-grid stat-grid-sm" aria-label="Subject statistics">
        <StatCard icon={Upload} label="Documents" value={subject.documentCount} />
        <StatCard icon={FileText} label="Examinations" value={subject.examCount} />
        <StatCard icon={BookOpen} label="Average score" value={formatPercent(subject.averagePercentage)} />
        <StatCard icon={NotebookPen} label="Attempts" value={subject.attemptCount} />
      </section>

      <div className="subject-header-actions">
        <Button variant="secondary" size="sm" icon={Pencil} onClick={openEdit}>Edit subject</Button>
        <Button variant="ghost" size="sm" icon={subject.archived ? ArchiveRestore : Archive} onClick={toggleArchive} loading={busy}>{subject.archived ? 'Restore' : 'Archive'}</Button>
        <Button variant="ghost" size="sm" icon={Trash2} onClick={() => setDeleteOpen(true)}>Delete</Button>
      </div>

      <section className="card">
        <div className="card-head">
          <h2><Upload size={18} aria-hidden="true" /> Study documents</h2>
          <Link to={`/upload?subjectId=${subject.id}`} className="text-link"><Plus size={14} aria-hidden="true" /> Add notes</Link>
        </div>
        {subject.recentDocuments.length === 0 ? (
          <EmptyState
            icon={Upload}
            title="No documents yet"
            description="Upload a lecture file or paste your notes so Zimamoto can build study material and examinations from them."
            action={<Link to={`/upload?subjectId=${subject.id}`} className="btn btn-primary btn-md"><Upload size={16} aria-hidden="true" /><span>Upload notes</span></Link>}
          />
        ) : (
          <div className="table-wrap">
            <table className="table">
              <thead>
                <tr><th scope="col">Document</th><th scope="col">Status</th><th scope="col">Text</th><th scope="col">Added</th><th scope="col"><span className="sr-only">Actions</span></th></tr>
              </thead>
              <tbody>
                {subject.recentDocuments.map((doc) => (
                  <tr key={doc.id}>
                    <td>
                      <span className="cell-title" title={doc.title}>{doc.title}</span>
                      <span className="cell-sub">{doc.source === 'paste' ? 'Pasted text' : doc.originalName || 'Uploaded file'}</span>
                    </td>
                    <td><DocumentStatusBadge status={doc.status} /></td>
                    <td>{doc.status === 'failed' ? <span className="muted">—</span> : `${doc.charCount.toLocaleString()} chars`}</td>
                    <td>{formatDateTime(doc.createdAt)}</td>
                    <td>
                      <div className="row-actions">
                        <button type="button" className="icon-btn" onClick={() => openPreview(doc)} aria-label={`Preview ${doc.title}`} title="Preview"><Eye size={16} aria-hidden="true" /></button>
                        <button type="button" className="icon-btn icon-btn-danger" onClick={() => setDeletingDoc(doc)} aria-label={`Delete ${doc.title}`} title="Delete"><Trash2 size={16} aria-hidden="true" /></button>
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {subject.documentCount > subject.recentDocuments.length ? (
          <p className="muted small">Showing the {subject.recentDocuments.length} most recent of {pluralize(subject.documentCount, 'document')}.</p>
        ) : null}
      </section>

      <section className="card">
        <div className="card-head">
          <h2><FileText size={18} aria-hidden="true" /> Examinations</h2>
          <Link to={`/generate?subjectId=${subject.id}`} className="text-link"><Sparkles size={14} aria-hidden="true" /> Generate new</Link>
        </div>
        {subject.recentExams.length === 0 ? (
          <EmptyState
            icon={FileText}
            title="No examinations yet"
            description="Generate a practice examination from this subject's documents, then review and publish it."
            action={<Link to={`/generate?subjectId=${subject.id}`} className="btn btn-primary btn-md"><Sparkles size={16} aria-hidden="true" /><span>Generate exam</span></Link>}
          />
        ) : (
          <ul className="row-list">
            {subject.recentExams.map((exam) => (
              <li key={exam.id} className="row-item">
                <div className="row-main">
                  <Link to={`/exams/${exam.id}/edit`} className="row-title">{exam.title}</Link>
                  <span className="row-sub">{pluralize(exam.questionCount, 'question')} · {exam.durationMinutes} min · best {formatPercent(exam.bestPercentage)}</span>
                </div>
                <div className="row-side">
                  <ExamStatusBadge status={exam.status} />
                  <GenerationBadge mode={exam.generationMode} />
                  {exam.status === 'published' ? <Link to={`/exams/${exam.id}/take`} className="btn btn-secondary btn-sm">Take</Link> : <Link to={`/exams/${exam.id}/edit`} className="btn btn-secondary btn-sm">Edit</Link>}
                </div>
              </li>
            ))}
          </ul>
        )}
        {subject.examCount > subject.recentExams.length ? (
          <Link to="/exams" className="text-link small">View all examinations</Link>
        ) : null}
      </section>

      <section className="card">
        <div className="card-head">
          <h2><NotebookPen size={18} aria-hidden="true" /> Study notes</h2>
          <Badge tone="info">Gemini AI</Badge>
        </div>
        <p className="muted">Select readable documents and let Gemini write simplified explanations, key terms, revision highlights and examples grounded in your material.</p>
        {usableDocs.length === 0 ? (
          <p className="muted">Add readable study documents to this subject before generating notes.</p>
        ) : (
          <div className="note-gen">
            <fieldset className="checkbox-fieldset">
              <legend>Source documents</legend>
              {usableDocs.map((doc) => (
                <label key={doc.id} className="checkbox-row">
                  <input type="checkbox" checked={validSelection.includes(doc.id)} onChange={() => toggleDocSelection(doc.id)} />
                  <span>{doc.title}</span>
                  {doc.status === 'partial' ? <Badge tone="warning">Partial text</Badge> : null}
                </label>
              ))}
            </fieldset>
            {noteError ? <ErrorBanner message={noteError} /> : null}
            <Button icon={Sparkles} onClick={generateNotes} loading={noteLoading} disabled={validSelection.length === 0}>
              {noteLoading ? 'Generating notes…' : `Generate study notes${validSelection.length ? ` from ${pluralize(validSelection.length, 'document')}` : ''}`}
            </Button>
          </div>
        )}

        {notes.length > 0 ? (
          <ul className="row-list notes-list">
            {notes.map((note) => (
              <li key={note.id} className="row-item">
                <div className="row-main">
                  <span className="row-title">{note.title}</span>
                  <span className="row-sub">{formatDateTime(note.createdAt)} · {pluralize(note.sections.length, 'section')} · {pluralize(note.keyTerms.length, 'key term')}</span>
                </div>
                <div className="row-side">
                  <Badge tone="info">Gemini AI</Badge>
                  <Button variant="ghost" size="sm" icon={Eye} onClick={() => setViewNote(note)}>View</Button>
                  <Button variant="ghost" size="sm" icon={Trash2} onClick={() => setDeletingNote(note)}>Delete</Button>
                </div>
              </li>
            ))}
          </ul>
        ) : null}
      </section>

      <SubjectFormModal
        open={editOpen}
        initial={subject}
        onClose={() => setEditOpen(false)}
        onSaved={(updated) => { setData((current) => (current ? { ...current, ...updated } : current)); setEditOpen(false); }}
      />

      {/* Document preview modal */}
      <Modal open={previewDoc !== null} title={previewDoc ? `Document preview — ${truncate(previewDoc.title, 50)}` : 'Document preview'} onClose={() => setPreviewDoc(null)} size="lg">
        {previewLoading ? <PageLoader label="Loading document text…" /> : previewDoc ? (
          <div className="doc-preview">
            <div className="chip-row">
              <DocumentStatusBadge status={previewDoc.status} />
              <Badge tone="neutral">{previewDoc.source === 'paste' ? 'Pasted text' : previewDoc.originalName || 'Uploaded file'}</Badge>
              <span className="muted small">{previewDoc.charCount.toLocaleString()} characters extracted</span>
            </div>
            {previewDoc.status === 'failed' ? (
              <ErrorBanner message={previewDoc.errorMessage ?? 'No readable text could be extracted from this document.'} />
            ) : (
              <>
                {previewDoc.status === 'partial' && previewDoc.errorMessage ? <div className="banner banner-warning" role="status">{previewDoc.errorMessage}</div> : null}
                <pre className="doc-text">{previewDoc.extractedText || previewDoc.preview}</pre>
              </>
            )}
          </div>
        ) : null}
      </Modal>

      <NoteViewModal note={viewNote} onClose={() => setViewNote(null)} />

      <ConfirmDialog open={deleteOpen} title="Delete subject?" message={`Delete "${subject.name}" and its documents? Subjects with recorded results must be archived instead.`} confirmLabel="Delete subject" loading={deleteLoading} onConfirm={confirmDeleteSubject} onCancel={() => setDeleteOpen(false)} />
      <ConfirmDialog open={deletingDoc !== null} title="Delete document?" message={deletingDoc ? `Delete "${deletingDoc.title}"? Existing notes and examinations that used it are not changed.` : ''} confirmLabel="Delete document" loading={docBusy} onConfirm={confirmDeleteDoc} onCancel={() => setDeletingDoc(null)} />
      <ConfirmDialog open={deletingNote !== null} title="Delete study notes?" message={deletingNote ? `Delete "${deletingNote.title}"?` : ''} confirmLabel="Delete notes" onConfirm={confirmDeleteNote} onCancel={() => setDeletingNote(null)} />
    </div>
  );
}
