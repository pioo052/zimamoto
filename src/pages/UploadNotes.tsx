import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { CheckCircle2, FileUp, Info, Trash2, Upload, FileText } from 'lucide-react';
import { useAuth } from '../contexts/AuthContext';
import { useToast } from '../contexts/ToastContext';
import { useAsync } from '../lib/useAsync';
import { ApiError, errorMessage, firstFieldErrors } from '../lib/errors';
import { formatBytes, formatDateTime, pluralize } from '../lib/format';
import type { StudyDocument } from '../types';
import { Button, ConfirmDialog, EmptyState, ErrorBanner, FormField, PageHeader, PageLoader, SelectInput, TextArea, TextInput } from '../components/ui';
import { DocumentStatusBadge } from '../components/status';

const ACCEPT = '.pdf,.docx,.txt,.md,.csv,.json,.html,.htm';
const ALLOWED_EXT = ['pdf', 'docx', 'txt', 'md', 'csv', 'json', 'html', 'htm'];
const MAX_BYTES = 10 * 1024 * 1024;

export function UploadPage() {
  const { api } = useAuth();
  const toast = useToast();
  const [searchParams] = useSearchParams();
  const initialSubject = Number(searchParams.get('subjectId') ?? 0) || '';

  const subjectsState = useAsync(() => api.listSubjects({ archived: 'active', sort: 'name' }), [api]);
  const [subjectId, setSubjectId] = useState<number | ''>(initialSubject);
  const [tab, setTab] = useState<'upload' | 'paste'>('upload');

  useEffect(() => {
    if (!subjectId && subjectsState.data && subjectsState.data.length > 0) {
      setSubjectId(subjectsState.data[0].id);
    }
  }, [subjectsState.data, subjectId]);

  const docsState = useAsync(
    () => (subjectId ? api.listDocuments({ subjectId: Number(subjectId) }) : Promise.resolve([])),
    [api, subjectId],
  );

  // Upload state
  const fileRef = useRef<HTMLInputElement>(null);
  const [file, setFile] = useState<File | null>(null);
  const [uploadTitle, setUploadTitle] = useState('');
  const [fileError, setFileError] = useState<string | null>(null);
  const [uploadError, setUploadError] = useState<string | null>(null);
  const [uploading, setUploading] = useState(false);
  const [lastDoc, setLastDoc] = useState<StudyDocument | null>(null);

  // Paste state
  const [pasteTitle, setPasteTitle] = useState('');
  const [pasteContent, setPasteContent] = useState('');
  const [pasteErrors, setPasteErrors] = useState<Record<string, string>>({});
  const [pasteError, setPasteError] = useState<string | null>(null);
  const [pasting, setPasting] = useState(false);

  const [deleting, setDeleting] = useState<StudyDocument | null>(null);
  const [deleteBusy, setDeleteBusy] = useState(false);

  const subjects = useMemo(() => subjectsState.data ?? [], [subjectsState.data]);
  const selectedSubject = subjects.find((s) => s.id === Number(subjectId)) ?? null;

  const pickFile = (picked: File | null) => {
    setFileError(null);
    setUploadError(null);
    setLastDoc(null);
    if (!picked) {
      setFile(null);
      return;
    }
    const ext = picked.name.split('.').pop()?.toLowerCase() ?? '';
    if (!ALLOWED_EXT.includes(ext)) {
      setFile(null);
      setFileError('Unsupported file type. Choose a PDF, DOCX, TXT, MD, CSV, JSON or HTML file.');
      return;
    }
    if (picked.size === 0) {
      setFile(null);
      setFileError('This file is empty.');
      return;
    }
    if (picked.size > MAX_BYTES) {
      setFile(null);
      setFileError(`This file is ${formatBytes(picked.size)}. The maximum size is 10 MB.`);
      return;
    }
    setFile(picked);
    if (!uploadTitle) setUploadTitle(picked.name.replace(/\.[^.]+$/, ''));
  };

  const submitUpload = async (event: FormEvent) => {
    event.preventDefault();
    setUploadError(null);
    if (!subjectId) {
      setUploadError('Choose a subject first.');
      return;
    }
    if (!file) {
      setFileError('Choose a file to upload.');
      return;
    }
    setUploading(true);
    try {
      const doc = await api.uploadDocument({ subjectId: Number(subjectId), title: uploadTitle.trim() || undefined, file });
      setLastDoc(doc);
      setFile(null);
      setUploadTitle('');
      if (fileRef.current) fileRef.current.value = '';
      if (doc.status === 'failed') {
        setUploadError(doc.errorMessage ?? 'The file was stored, but no readable text could be extracted.');
      } else {
        toast.success(doc.status === 'partial' ? 'File uploaded. Only part of its text could be read.' : 'File uploaded and text extracted.');
      }
      docsState.reload();
    } catch (err) {
      if (err instanceof ApiError) setUploadError(err.fieldError('file') ?? err.fieldError('subjectId') ?? err.message);
      else setUploadError(errorMessage(err));
    } finally {
      setUploading(false);
    }
  };

  const submitPaste = async (event: FormEvent) => {
    event.preventDefault();
    setPasteError(null);
    const errors: Record<string, string> = {};
    if (!subjectId) errors.subjectId = 'Choose a subject first.';
    if (pasteTitle.trim().length < 1) errors.title = 'Enter a title for these notes.';
    if (pasteContent.trim().length < 20) errors.content = 'Add at least 20 characters of study text.';
    setPasteErrors(errors);
    if (Object.keys(errors).length) return;
    setPasting(true);
    try {
      const doc = await api.pasteDocument({ subjectId: Number(subjectId), title: pasteTitle.trim(), content: pasteContent.trim() });
      setLastDoc(doc);
      setPasteTitle('');
      setPasteContent('');
      toast.success('Notes saved and ready to use.');
      docsState.reload();
    } catch (err) {
      if (err instanceof ApiError) {
        setPasteErrors(firstFieldErrors(err.errors));
        setPasteError(err.message);
      } else {
        setPasteError(errorMessage(err));
      }
    } finally {
      setPasting(false);
    }
  };

  const confirmDelete = async () => {
    if (!deleting) return;
    setDeleteBusy(true);
    try {
      await api.deleteDocument(deleting.id);
      toast.success('Document deleted.');
      setDeleting(null);
      if (lastDoc?.id === deleting.id) setLastDoc(null);
      docsState.reload();
    } catch (err) {
      toast.error(errorMessage(err));
      setDeleting(null);
    } finally {
      setDeleteBusy(false);
    }
  };

  if (subjectsState.loading && !subjectsState.data) return <PageLoader label="Loading subjects…" />;

  return (
    <div className="page-stack">
      <PageHeader
        title="Study material"
        description="Upload lecture files or paste text notes. Zimamoto extracts the text so you can generate study notes and practice examinations from it."
      />

      {subjectsState.error ? <ErrorBanner message={subjectsState.error} onRetry={subjectsState.reload} /> : null}

      {subjects.length === 0 ? (
        <div className="card">
          <EmptyState
            icon={FileText}
            title="Create a subject first"
            description="Study documents belong to a subject. Create one, then come back to add your notes."
            action={<Link to="/subjects?new=1" className="btn btn-primary btn-md">Create subject</Link>}
          />
        </div>
      ) : (
        <div className="upload-layout">
          <div className="page-stack">
            <section className="card">
              <div className="card-head">
                <h2><Upload size={18} aria-hidden="true" /> Add study material</h2>
              </div>
              <FormField label="Subject" htmlFor="upload-subject">
                <SelectInput id="upload-subject" value={subjectId} onChange={(e) => { setSubjectId(e.target.value ? Number(e.target.value) : ''); setLastDoc(null); }}>
                  <option value="">Choose a subject…</option>
                  {subjects.map((s) => <option key={s.id} value={s.id}>{s.name}{s.code ? ` (${s.code})` : ''}</option>)}
                </SelectInput>
              </FormField>

              <div className="tabs" role="tablist" aria-label="Add study material">
                <button type="button" role="tab" id="tab-upload" aria-selected={tab === 'upload'} aria-controls="panel-upload" className={`tab ${tab === 'upload' ? 'tab-active' : ''}`} onClick={() => setTab('upload')}>Upload a file</button>
                <button type="button" role="tab" id="tab-paste" aria-selected={tab === 'paste'} aria-controls="panel-paste" className={`tab ${tab === 'paste' ? 'tab-active' : ''}`} onClick={() => setTab('paste')}>Paste text</button>
              </div>

              {tab === 'upload' ? (
                <form id="panel-upload" role="tabpanel" aria-labelledby="tab-upload" onSubmit={submitUpload} noValidate className="form-stack">
                  <FormField label="File" htmlFor="upload-file" error={fileError} hint="PDF, DOCX, TXT, MD, CSV, JSON or HTML. Maximum 10 MB.">
                    <div className={`file-drop ${file ? 'file-drop-has' : ''}`}>
                      <input
                        ref={fileRef}
                        id="upload-file"
                        type="file"
                        accept={ACCEPT}
                        className="file-input"
                        onChange={(e) => pickFile(e.target.files?.[0] ?? null)}
                      />
                      {file ? (
                        <div className="file-meta">
                          <FileUp size={18} aria-hidden="true" />
                          <div><strong>{file.name}</strong><span>{formatBytes(file.size)}</span></div>
                        </div>
                      ) : (
                        <p className="muted">Choose a file from your device.</p>
                      )}
                    </div>
                  </FormField>
                  <FormField label="Document title" htmlFor="upload-title" optional hint="Used as the source name in notes and questions. Defaults to the file name.">
                    <TextInput id="upload-title" value={uploadTitle} onChange={(e) => setUploadTitle(e.target.value)} placeholder="e.g. Week 3 — Photosynthesis" maxLength={140} />
                  </FormField>
                  {uploadError ? <ErrorBanner message={uploadError} /> : null}
                  <div className="form-actions">
                    <Button type="submit" icon={Upload} loading={uploading} disabled={!subjectId}>{uploading ? 'Uploading and extracting text…' : 'Upload document'}</Button>
                  </div>
                  <p className="hint-text">Text is extracted on the server and the original file is stored securely outside the public web folder. Scanned or image-only PDFs cannot be read because OCR is not supported.</p>
                </form>
              ) : (
                <form id="panel-paste" role="tabpanel" aria-labelledby="tab-paste" onSubmit={submitPaste} noValidate className="form-stack">
                  <FormField label="Title" htmlFor="paste-title" error={pasteErrors.title}>
                    <TextInput id="paste-title" value={pasteTitle} onChange={(e) => setPasteTitle(e.target.value)} invalid={Boolean(pasteErrors.title)} placeholder="e.g. Cell Biology — Lecture 2" maxLength={140} />
                  </FormField>
                  <FormField label="Study text" htmlFor="paste-content" error={pasteErrors.content} hint="Paste your lecture notes, typed summaries or copied text. At least 20 characters.">
                    <TextArea id="paste-content" rows={10} value={pasteContent} onChange={(e) => setPasteContent(e.target.value)} invalid={Boolean(pasteErrors.content)} placeholder="Paste your notes here…" maxLength={500000} />
                  </FormField>
                  <p className="muted small">{pasteContent.trim().length.toLocaleString()} characters</p>
                  {pasteErrors.subjectId ? <ErrorBanner message={pasteErrors.subjectId} /> : null}
                  {pasteError ? <ErrorBanner message={pasteError} /> : null}
                  <div className="form-actions">
                    <Button type="submit" icon={CheckCircle2} loading={pasting} disabled={!subjectId}>{pasting ? 'Saving notes…' : 'Save text notes'}</Button>
                  </div>
                </form>
              )}

              {lastDoc ? (
                <div className={`banner ${lastDoc.status === 'failed' ? 'banner-error' : lastDoc.status === 'partial' ? 'banner-warning' : 'banner-success'}`} role="status">
                  <CheckCircle2 size={18} aria-hidden="true" />
                  <div className="banner-body">
                    <p>
                      <strong>{lastDoc.title}</strong> — {lastDoc.status === 'ready' ? 'text extracted and ready to use' : lastDoc.status === 'partial' ? 'only part of the text could be read' : 'saved, but no readable text was found'}.
                      {lastDoc.status !== 'failed' ? ` ${lastDoc.charCount.toLocaleString()} characters available.` : ''}
                    </p>
                    {lastDoc.errorMessage ? <p className="small">{lastDoc.errorMessage}</p> : null}
                    {lastDoc.status !== 'failed' && selectedSubject ? (
                      <Link to={`/subjects/${selectedSubject.id}`} className="text-link">Open subject workspace to generate notes or an exam</Link>
                    ) : null}
                  </div>
                </div>
              ) : null}
            </section>
          </div>

          <aside className="page-stack">
            <section className="card">
              <div className="card-head"><h2><Info size={18} aria-hidden="true" /> Supported material</h2></div>
              <ul className="info-list">
                <li><strong>TXT, MD, CSV, JSON, HTML</strong> — text is read directly.</li>
                <li><strong>DOCX</strong> — text is extracted on the server from the Word document.</li>
                <li><strong>PDF</strong> — text is extracted only from text-based PDFs. Scanned PDFs are marked unreadable; OCR is not supported.</li>
              </ul>
            </section>

            <section className="card">
              <div className="card-head">
                <h2>Documents{selectedSubject ? ` in ${selectedSubject.name}` : ''}</h2>
              </div>
              {docsState.loading && !docsState.data ? <PageLoader label="Loading documents…" /> : docsState.error ? <ErrorBanner message={docsState.error} onRetry={docsState.reload} /> : (docsState.data ?? []).length === 0 ? (
                <p className="muted">No documents yet{selectedSubject ? ` in ${selectedSubject.name}` : ''}. Add one to get started.</p>
              ) : (
                <ul className="row-list">
                  {(docsState.data ?? []).map((doc) => (
                    <li key={doc.id} className="row-item row-item-wrap">
                      <div className="row-main">
                        <span className="row-title" title={doc.title}>{doc.title}</span>
                        <span className="row-sub">
                          {doc.source === 'paste' ? 'Pasted text' : doc.originalName || 'Uploaded file'} · {doc.sizeBytes.toLocaleString()} bytes · {formatDateTime(doc.createdAt)}
                        </span>
                        {doc.errorMessage ? <span className="row-sub text-warning">{doc.errorMessage}</span> : null}
                      </div>
                      <div className="row-side">
                        <DocumentStatusBadge status={doc.status} />
                        <button type="button" className="icon-btn icon-btn-danger" onClick={() => setDeleting(doc)} aria-label={`Delete ${doc.title}`}><Trash2 size={16} aria-hidden="true" /></button>
                      </div>
                    </li>
                  ))}
                </ul>
              )}
              {docsState.data && docsState.data.length > 0 ? <p className="muted small">{pluralize(docsState.data.length, 'document')}.</p> : null}
            </section>

          </aside>
        </div>
      )}

      <ConfirmDialog
        open={deleting !== null}
        title="Delete document?"
        message={deleting ? `Delete "${deleting.title}"? Existing notes and examinations that used it are not changed.` : ''}
        confirmLabel="Delete document"
        loading={deleteBusy}
        onConfirm={confirmDelete}
        onCancel={() => setDeleting(null)}
      />
    </div>
  );
}
