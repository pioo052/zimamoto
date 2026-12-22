import { useDeferredValue, useEffect, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { Archive, ArchiveRestore, BookOpen, Pencil, Plus, Search, Trash2 } from 'lucide-react';
import { useAuth } from '../contexts/AuthContext';
import { useToast } from '../contexts/ToastContext';
import { useAsync } from '../lib/useAsync';
import { errorMessage } from '../lib/errors';
import { formatPercent, pluralize } from '../lib/format';
import type { Subject } from '../types';
import { Badge, Button, ConfirmDialog, EmptyState, ErrorBanner, PageHeader, PageLoader, SelectInput } from '../components/ui';
import { SubjectFormModal } from '../components/SubjectFormModal';

export function SubjectsPage() {
  const { api } = useAuth();
  const toast = useToast();
  const navigate = useNavigate();
  const [searchParams, setSearchParams] = useSearchParams();
  const [search, setSearch] = useState('');
  const deferredSearch = useDeferredValue(search);
  const [archived, setArchived] = useState<'active' | 'only' | 'all'>('active');
  const [sort, setSort] = useState<'recent' | 'name'>('recent');
  const { data, loading, error, reload } = useAsync(
    () => api.listSubjects({ search: deferredSearch, archived, sort }),
    [api, deferredSearch, archived, sort],
  );
  const [modalOpen, setModalOpen] = useState(searchParams.get('new') === '1');
  const [editing, setEditing] = useState<Subject | null>(null);
  const [deleting, setDeleting] = useState<Subject | null>(null);
  const [deleteLoading, setDeleteLoading] = useState(false);
  const [busyId, setBusyId] = useState<number | null>(null);

  useEffect(() => {
    if (searchParams.get('new') === '1') {
      setModalOpen(true);
      searchParams.delete('new');
      setSearchParams(searchParams, { replace: true });
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const closeModal = () => {
    setModalOpen(false);
    setEditing(null);
  };

  const onSaved = (subject: Subject, created: boolean) => {
    closeModal();
    reload();
    if (created) navigate(`/subjects/${subject.id}`);
  };

  const toggleArchive = async (subject: Subject) => {
    setBusyId(subject.id);
    try {
      if (subject.archived) {
        await api.restoreSubject(subject.id);
        toast.success(`Restored "${subject.name}".`);
      } else {
        await api.archiveSubject(subject.id);
        toast.success(`Archived "${subject.name}".`);
      }
      reload();
    } catch (err) {
      toast.error(errorMessage(err));
      reload();
    } finally {
      setBusyId(null);
    }
  };

  const confirmDelete = async () => {
    if (!deleting) return;
    setDeleteLoading(true);
    try {
      await api.deleteSubject(deleting.id);
      toast.success(`Deleted "${deleting.name}".`);
      setDeleting(null);
      reload();
    } catch (err) {
      toast.error(errorMessage(err));
      setDeleting(null);
      reload();
    } finally {
      setDeleteLoading(false);
    }
  };

  return (
    <div className="page-stack">
      <PageHeader
        title="Subjects"
        description="Group your study documents and examinations by course."
        actions={<Button icon={Plus} onClick={() => { setEditing(null); setModalOpen(true); }}>New subject</Button>}
      />

      <div className="toolbar card">
        <div className="search-box">
          <Search size={16} aria-hidden="true" />
          <input type="search" className="input input-with-icon" placeholder="Search subjects by name, code or description" aria-label="Search subjects" value={search} onChange={(e) => setSearch(e.target.value)} />
        </div>
        <div className="toolbar-filters">
          <label className="inline-field">
            <span>Show</span>
            <SelectInput value={archived} onChange={(e) => setArchived(e.target.value as 'active' | 'only' | 'all')} aria-label="Filter by archive status">
              <option value="active">Active</option>
              <option value="only">Archived</option>
              <option value="all">All</option>
            </SelectInput>
          </label>
          <label className="inline-field">
            <span>Sort</span>
            <SelectInput value={sort} onChange={(e) => setSort(e.target.value as 'recent' | 'name')} aria-label="Sort subjects">
              <option value="recent">Recently updated</option>
              <option value="name">Name (A–Z)</option>
            </SelectInput>
          </label>
        </div>
      </div>

      {error ? <ErrorBanner message={error} onRetry={reload} /> : null}

      {loading && !data ? (
        <PageLoader label="Loading subjects…" />
      ) : data && data.length === 0 ? (
        <div className="card">
          <EmptyState
            icon={BookOpen}
            title={deferredSearch ? 'No subjects match your search' : archived === 'only' ? 'No archived subjects' : 'No subjects yet'}
            description={deferredSearch ? 'Try a different name, code or keyword.' : archived === 'only' ? 'Archive a subject to hide it from your active list without deleting its history.' : 'Create your first subject to start organising notes and examinations.'}
            action={!deferredSearch && archived !== 'only' ? <Button icon={Plus} onClick={() => { setEditing(null); setModalOpen(true); }}>Create subject</Button> : undefined}
          />
        </div>
      ) : (
        <div className="card-grid">
          {(data ?? []).map((subject) => (
            <article key={subject.id} className={`card subject-card ${subject.archived ? 'subject-archived' : ''}`}>
              <div className="subject-card-head">
                <div>
                  <h2 className="subject-name"><Link to={`/subjects/${subject.id}`}>{subject.name}</Link></h2>
                  <div className="chip-row">
                    {subject.code ? <Badge tone="info">{subject.code}</Badge> : null}
                    {subject.academicYear ? <Badge tone="neutral">{subject.academicYear}</Badge> : null}
                    {subject.archived ? <Badge tone="warning">Archived</Badge> : null}
                  </div>
                </div>
              </div>
              {subject.description ? <p className="subject-desc">{subject.description}</p> : <p className="subject-desc muted">No description added.</p>}
              <dl className="subject-stats">
                <div><dt>Documents</dt><dd>{subject.documentCount}</dd></div>
                <div><dt>Examinations</dt><dd>{subject.examCount}</dd></div>
                <div><dt>Average score</dt><dd>{formatPercent(subject.averagePercentage)}</dd></div>
              </dl>
              <div className="subject-card-foot">
                <Link to={`/subjects/${subject.id}`} className="btn btn-primary btn-sm">Open workspace</Link>
                <div className="card-actions">
                  <button type="button" className="icon-btn" onClick={() => { setEditing(subject); setModalOpen(true); }} aria-label={`Edit ${subject.name}`} title="Edit"><Pencil size={16} aria-hidden="true" /></button>
                  <button type="button" className="icon-btn" disabled={busyId === subject.id} onClick={() => toggleArchive(subject)} aria-label={subject.archived ? `Restore ${subject.name}` : `Archive ${subject.name}`} title={subject.archived ? 'Restore' : 'Archive'}>
                    {subject.archived ? <ArchiveRestore size={16} aria-hidden="true" /> : <Archive size={16} aria-hidden="true" />}
                  </button>
                  <button type="button" className="icon-btn icon-btn-danger" onClick={() => setDeleting(subject)} aria-label={`Delete ${subject.name}`} title="Delete"><Trash2 size={16} aria-hidden="true" /></button>
                </div>
              </div>
            </article>
          ))}
        </div>
      )}

      {data ? <p className="muted small">{pluralize(data.length, 'subject')} shown.</p> : null}

      <SubjectFormModal open={modalOpen} initial={editing} onClose={closeModal} onSaved={onSaved} />

      <ConfirmDialog
        open={deleting !== null}
        title="Delete subject?"
        message={deleting ? `Delete "${deleting.name}" and its documents? Examinations in this subject are kept, but their subject link is removed. Subjects with recorded results must be archived instead.` : ''}
        confirmLabel="Delete subject"
        loading={deleteLoading}
        onConfirm={confirmDelete}
        onCancel={() => setDeleting(null)}
      />
    </div>
  );
}
