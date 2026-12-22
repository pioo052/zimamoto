import { useDeferredValue, useState } from 'react';
import { Link } from 'react-router-dom';
import { ClipboardCheck, FileText, Play, Search, Sparkles, Trash2 } from 'lucide-react';
import { useAuth } from '../contexts/AuthContext';
import { useToast } from '../contexts/ToastContext';
import { useAsync } from '../lib/useAsync';
import { errorMessage } from '../lib/errors';
import { DIFFICULTY_LABELS, formatDateTime, formatPercent, pluralize } from '../lib/format';
import type { Exam } from '../types';
import { Button, ConfirmDialog, EmptyState, ErrorBanner, PageHeader, PageLoader, SelectInput } from '../components/ui';
import { ExamStatusBadge, GenerationBadge } from '../components/status';

export function ExamsPage() {
  const { api } = useAuth();
  const toast = useToast();
  const [search, setSearch] = useState('');
  const deferredSearch = useDeferredValue(search);
  const [status, setStatus] = useState('');
  const { data, loading, error, reload } = useAsync(
    () => api.listExams({ status: status || undefined, search: deferredSearch }),
    [api, status, deferredSearch],
  );
  const [deleting, setDeleting] = useState<Exam | null>(null);
  const [deleteBusy, setDeleteBusy] = useState(false);

  const confirmDelete = async (force: boolean) => {
    if (!deleting) return;
    setDeleteBusy(true);
    try {
      await api.deleteExam(deleting.id, force);
      toast.success('Examination deleted.');
      setDeleting(null);
      reload();
    } catch (err) {
      toast.error(errorMessage(err));
      setDeleting(null);
      reload();
    } finally {
      setDeleteBusy(false);
    }
  };

  const exams = data ?? [];

  return (
    <div className="page-stack">
      <PageHeader
        title="My examinations"
        description="Review drafts, take published examinations, and reopen your results."
        actions={<Link to="/generate" className="btn btn-primary btn-md"><Sparkles size={16} aria-hidden="true" /><span>Generate examination</span></Link>}
      />

      <div className="toolbar card">
        <div className="search-box">
          <Search size={16} aria-hidden="true" />
          <input type="search" className="input input-with-icon" placeholder="Search examinations by title" aria-label="Search examinations" value={search} onChange={(e) => setSearch(e.target.value)} />
        </div>
        <div className="toolbar-filters">
          <label className="inline-field">
            <span>Status</span>
            <SelectInput value={status} onChange={(e) => setStatus(e.target.value)} aria-label="Filter by status">
              <option value="">All</option>
              <option value="draft">Drafts</option>
              <option value="published">Published</option>
            </SelectInput>
          </label>
        </div>
      </div>

      {error ? <ErrorBanner message={error} onRetry={reload} /> : null}

      {loading && !data ? (
        <PageLoader label="Loading examinations…" />
      ) : exams.length === 0 ? (
        <div className="card">
          <EmptyState
            icon={FileText}
            title={deferredSearch || status ? 'No examinations match your filters' : 'No examinations yet'}
            description={deferredSearch || status ? 'Try a different search or status filter.' : 'Generate a practice examination from your notes, or create a manual draft.'}
            action={!deferredSearch && !status ? <Link to="/generate" className="btn btn-primary btn-md"><Sparkles size={16} aria-hidden="true" /><span>Generate examination</span></Link> : undefined}
          />
        </div>
      ) : (
        <div className="page-stack">
          {exams.map((exam) => {
            const editPath = `/exams/${exam.id}/edit`;
            return (
              <article key={exam.id} className="card exam-row-card">
                <div className="exam-row-main">
                  <div className="chip-row">
                    <ExamStatusBadge status={exam.status} />
                    <GenerationBadge mode={exam.generationMode} />
                    <span className="badge badge-neutral">{DIFFICULTY_LABELS[exam.difficulty]}</span>
                  </div>
                  <h2 className="exam-row-title"><Link to={editPath}>{exam.title}</Link></h2>
                  <p className="muted small">
                    {exam.subjectName ?? 'No subject'} · {pluralize(exam.questionCount, 'question')} · {exam.totalMarks} marks · {exam.durationMinutes} min · updated {formatDateTime(exam.updatedAt)}
                  </p>
                  <p className="muted small">
                    {exam.attemptCount > 0 ? `${pluralize(exam.attemptCount, 'submitted attempt')} · best score ${formatPercent(exam.bestPercentage)}` : 'No submitted attempts yet'}
                  </p>
                </div>
                <div className="exam-row-actions">
                  {exam.status === 'published' ? (
                    <Link to={`/exams/${exam.id}/take`} className="btn btn-primary btn-sm"><Play size={15} aria-hidden="true" /><span>Take examination</span></Link>
                  ) : (
                    <Link to={editPath} className="btn btn-primary btn-sm">Review draft</Link>
                  )}
                  <Link to={editPath} className="btn btn-secondary btn-sm">Manage</Link>
                  {exam.attemptCount > 0 ? (
                    <Link to={`${editPath}#attempts`} className="btn btn-ghost btn-sm"><ClipboardCheck size={15} aria-hidden="true" /><span>Results</span></Link>
                  ) : null}
                  <Button variant="ghost" size="sm" icon={Trash2} onClick={() => setDeleting(exam)}>Delete</Button>
                </div>
              </article>
            );
          })}
          <p className="muted small">{pluralize(exams.length, 'examination')}.</p>
        </div>
      )}

      <ConfirmDialog
        open={deleting !== null}
        title={deleting && deleting.attemptCount > 0 ? 'Delete examination and attempts?' : 'Delete examination?'}
        message={deleting && deleting.attemptCount > 0
          ? `"${deleting.title}" has ${pluralize(deleting.attemptCount, 'submitted attempt')}. Deleting it also removes those attempts and their results. This cannot be undone.`
          : deleting ? `Delete "${deleting.title}"? This cannot be undone.` : ''}
        confirmLabel="Delete permanently"
        loading={deleteBusy}
        onConfirm={() => confirmDelete(Boolean(deleting && deleting.attemptCount > 0))}
        onCancel={() => setDeleting(null)}
      />
    </div>
  );
}
