import { useEffect, useState, type FormEvent } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import {
  ArrowLeft, CheckCircle2, ClipboardCheck, Eye, FilePlus2, Pencil, Play, Plus, RefreshCw, Rocket, Settings, Trash2, Undo2, XCircle,
} from 'lucide-react';
import { useAuth } from '../contexts/AuthContext';
import { useToast } from '../contexts/ToastContext';
import { useAsync } from '../lib/useAsync';
import { ApiError, errorMessage, firstFieldErrors } from '../lib/errors';
import { DIFFICULTY_LABELS, QUESTION_TYPE_LABELS, formatDateTime, formatPercent, pluralize } from '../lib/format';
import type { Difficulty, Exam, Question, QuestionInput, QuestionType } from '../types';
import {
  Badge, Button, ConfirmDialog, EmptyState, ErrorBanner, FormField, Modal, PageHeader, PageLoader, SelectInput, TextArea, TextInput,
} from '../components/ui';
import { AttemptStatusBadge, ExamStatusBadge, GenerationBadge } from '../components/status';

const TYPE_OPTIONS: QuestionType[] = ['mcq', 'true_false', 'short_answer'];
const DIFFICULTIES: Difficulty[] = ['easy', 'medium', 'hard', 'advanced'];

/* ---------- Question add/edit modal ---------- */
interface QuestionModalProps {
  open: boolean;
  initial: Question | null;
  exam: Exam;
  onClose: () => void;
  onSaved: () => void;
}

function QuestionFormModal({ open, initial, exam, onClose, onSaved }: QuestionModalProps) {
  const { api } = useAuth();
  const toast = useToast();
  const [type, setType] = useState<QuestionType>('mcq');
  const [questionText, setQuestionText] = useState('');
  const [options, setOptions] = useState<string[]>(['', '', '', '']);
  const [difficulty, setDifficulty] = useState<Difficulty>('medium');
  const [marks, setMarks] = useState(1);
  const [sourceReference, setSourceReference] = useState('');
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [message, setMessage] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (!open) return;
    if (initial) {
      setType(initial.type);
      setQuestionText(initial.questionText);
      setOptions(initial.type === 'mcq' ? [...initial.options] : ['', '', '', '']);
      setDifficulty(initial.difficulty);
      setMarks(initial.marks);
      setSourceReference(initial.sourceReference ?? '');
    } else {
      setType('mcq');
      setQuestionText('');
      setOptions(['', '', '', '']);
      setDifficulty(exam.difficulty);
      setMarks(1);
      setSourceReference('');
    }
    setErrors({});
    setMessage(null);
  }, [open, initial, exam.difficulty]);

  const changeType = (next: QuestionType) => {
    setType(next);
    setErrors({});
    if (next === 'mcq') {
      setOptions((opts) => (opts.length >= 2 ? opts : ['', '', '', '']));
      setMarks((m) => (m === 2 && !initial ? 1 : m));
    } else if (next === 'true_false') {
      setMarks((m) => (m === 2 && !initial ? 1 : m));
    } else {
      setOptions(['', '', '', '']);
      setMarks((m) => (m === 1 && !initial ? 2 : m));
    }
  };

  const setOption = (index: number, value: string) => {
    setOptions((opts) => {
      const next = [...opts];
      next[index] = value;
      return next;
    });
  };

  const removeOption = (index: number) => {
    setOptions((opts) => (opts.length <= 2 ? opts : opts.filter((_, i) => i !== index)));
  };

  const onSubmit = async (event: FormEvent) => {
    event.preventDefault();
    setErrors({});
    setMessage(null);
    const local: Record<string, string> = {};
    if (questionText.trim().length < 5) local.questionText = 'Question text must be at least 5 characters.';
    if (!Number.isInteger(marks) || marks < 1 || marks > 10) local.marks = 'Marks must be between 1 and 10.';
    let cleanedOptions: string[] = [];
    if (type === 'mcq') {
      cleanedOptions = options.map((o) => o.trim()).filter(Boolean);
      if (cleanedOptions.length < 2) local.options = 'Add at least two answer options.';
    } else if (type === 'true_false') {
      cleanedOptions = ['True', 'False'];
    }
    setErrors(local);
    if (Object.keys(local).length) return;

    const payload: QuestionInput = {
      type, questionText: questionText.trim(), options: cleanedOptions, difficulty, marks: Number(marks), sourceReference: sourceReference.trim() || null,
    };
    setSaving(true);
    try {
      if (initial) await api.updateQuestion(exam.id, initial.id, payload);
      else await api.addQuestion(exam.id, payload);
      toast.success(initial ? 'Question updated.' : 'Question added.');
      onSaved();
      onClose();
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
      title={initial ? `Edit question ${initial.position}` : 'Add a question'}
      onClose={saving ? () => undefined : onClose}
      size="lg"
      footer={(
        <>
          <Button variant="secondary" onClick={onClose} disabled={saving}>Cancel</Button>
          <Button type="submit" form="question-form" loading={saving}>{initial ? 'Save question' : 'Add question'}</Button>
        </>
      )}
    >
      {message ? <ErrorBanner message={message} /> : null}
      <form id="question-form" onSubmit={onSubmit} noValidate className="form-stack">
        <div className="form-row">
          <FormField label="Question type" htmlFor="q-type">
            <SelectInput id="q-type" value={type} onChange={(e) => changeType(e.target.value as QuestionType)}>
              {TYPE_OPTIONS.map((t) => <option key={t} value={t}>{QUESTION_TYPE_LABELS[t]}</option>)}
            </SelectInput>
          </FormField>
          <FormField label="Difficulty" htmlFor="q-difficulty">
            <SelectInput id="q-difficulty" value={difficulty} onChange={(e) => setDifficulty(e.target.value as Difficulty)}>
              {DIFFICULTIES.map((d) => <option key={d} value={d}>{DIFFICULTY_LABELS[d]}</option>)}
            </SelectInput>
          </FormField>
          <FormField label="Marks" htmlFor="q-marks" error={errors.marks}>
            <TextInput id="q-marks" type="number" min={1} max={10} value={marks} onChange={(e) => setMarks(Number(e.target.value))} invalid={Boolean(errors.marks)} />
          </FormField>
        </div>

        <p className="hint-text">The correct answers and explanations are generated by the AI after the student submits the examination. They are not written here.</p>

        <FormField label="Question text" htmlFor="q-text" error={errors.questionText}>
          <TextArea id="q-text" rows={3} value={questionText} onChange={(e) => setQuestionText(e.target.value)} invalid={Boolean(errors.questionText)} placeholder="Write the question clearly." maxLength={2000} />
        </FormField>

        {type === 'mcq' ? (
          <div className="field">
            <span className="field-label">Answer options</span>
            <p className="field-hint">Add 2 to 6 options. Do not mark the correct one; the AI writes the answer key after the student submits.</p>
            <div className="option-editor">
              {options.map((option, index) => (
                <div key={index} className="option-editor-row">
                  <TextInput value={option} onChange={(e) => setOption(index, e.target.value)} placeholder={`Option ${index + 1}`} aria-label={`Option ${index + 1}`} maxLength={500} />
                  {options.length > 2 ? (
                    <button type="button" className="icon-btn icon-btn-danger" onClick={() => removeOption(index)} aria-label={`Remove option ${index + 1}`}><XCircle size={16} aria-hidden="true" /></button>
                  ) : null}
                </div>
              ))}
            </div>
            {options.length < 6 ? (
              <Button variant="ghost" size="sm" icon={Plus} onClick={() => setOptions((opts) => [...opts, ''])}>Add option</Button>
            ) : null}
            {errors.options ? <p className="field-error" role="alert">{errors.options}</p> : null}
          </div>
        ) : null}

        <FormField label="Source reference" htmlFor="q-source" optional hint="Which document or section does this question come from?">
          <TextInput id="q-source" value={sourceReference} onChange={(e) => setSourceReference(e.target.value)} placeholder="e.g. Week 3 Notes" maxLength={200} />
        </FormField>
      </form>
    </Modal>
  );
}

/* ---------- Exam draft page ---------- */
export function ExamDraftPage() {
  const { id } = useParams();
  const examId = Number(id);
  const { api } = useAuth();
  const toast = useToast();
  const navigate = useNavigate();

  const { data: exam, loading, error, reload, setData } = useAsync(async () => {
    if (!Number.isInteger(examId) || examId <= 0) throw new ApiError(404, 'Examination not found.');
    return api.getExam(examId);
  }, [api, examId]);

  const attemptsState = useAsync(
    () => (Number.isInteger(examId) && examId > 0 ? api.listExamAttempts(examId) : Promise.resolve([])),
    [api, examId, exam?.attemptCount, exam?.status],
  );
  const subjectsState = useAsync(() => api.listSubjects({ archived: 'active', sort: 'name' }), [api]);

  const [questionModal, setQuestionModal] = useState<{ open: boolean; initial: Question | null }>({ open: false, initial: null });
  const [settingsOpen, setSettingsOpen] = useState(false);
  const [settings, setSettings] = useState({ title: '', description: '', subjectId: '' as number | '', difficulty: 'medium' as Difficulty, durationMinutes: 30 });
  const [settingsErrors, setSettingsErrors] = useState<Record<string, string>>({});
  const [settingsMessage, setSettingsMessage] = useState<string | null>(null);
  const [settingsSaving, setSettingsSaving] = useState(false);
  const [deletingQ, setDeletingQ] = useState<Question | null>(null);
  const [busyAction, setBusyAction] = useState<string | null>(null);
  const [actionError, setActionError] = useState<string | null>(null);
  const [publishOpen, setPublishOpen] = useState(false);
  const [regenerateAllOpen, setRegenerateAllOpen] = useState(false);
  const [deleteExamOpen, setDeleteExamOpen] = useState(false);

  if (loading && !exam) return <PageLoader label="Loading examination…" />;
  if (error && !exam) {
    return (
      <div className="page-stack">
        <ErrorBanner message={error} onRetry={reload} />
        <Link to="/exams" className="btn btn-secondary btn-md"><ArrowLeft size={16} aria-hidden="true" /><span>Back to examinations</span></Link>
      </div>
    );
  }
  if (!exam) return null;

  const questions = exam.questions ?? [];
  const isDraft = exam.status === 'draft';
  const canRegenerate = isDraft && exam.generationMode !== 'manual';
  const subjects = subjectsState.data ?? [];

  const openSettings = () => {
    setSettings({ title: exam.title, description: exam.description ?? '', subjectId: exam.subjectId ?? '', difficulty: exam.difficulty, durationMinutes: exam.durationMinutes });
    setSettingsErrors({});
    setSettingsMessage(null);
    setSettingsOpen(true);
  };

  const saveSettings = async (event: FormEvent) => {
    event.preventDefault();
    setSettingsErrors({});
    setSettingsMessage(null);
    const local: Record<string, string> = {};
    if (settings.title.trim().length < 2) local.title = 'Enter an examination title.';
    if (!Number.isInteger(settings.durationMinutes) || settings.durationMinutes < 5 || settings.durationMinutes > 300) local.durationMinutes = 'Time limit must be between 5 and 300 minutes.';
    setSettingsErrors(local);
    if (Object.keys(local).length) return;
    setSettingsSaving(true);
    try {
      const updated = await api.updateExam(exam.id, {
        title: settings.title.trim(), description: settings.description.trim() || null, subjectId: settings.subjectId === '' ? null : Number(settings.subjectId), difficulty: settings.difficulty, durationMinutes: settings.durationMinutes,
      });
      setData(updated);
      setSettingsOpen(false);
      toast.success('Examination settings saved.');
    } catch (err) {
      if (err instanceof ApiError) {
        setSettingsErrors(firstFieldErrors(err.errors));
        setSettingsMessage(err.message);
      } else {
        setSettingsMessage(errorMessage(err));
      }
    } finally {
      setSettingsSaving(false);
    }
  };

  const publish = async () => {
    setBusyAction('publish');
    setActionError(null);
    try {
      const updated = await api.publishExam(exam.id);
      setData(updated);
      setPublishOpen(false);
      toast.success('Examination published. It is now available to take.');
      attemptsState.reload();
    } catch (err) {
      setPublishOpen(false);
      if (err instanceof ApiError && err.errors.questions?.length) setActionError(`${err.message} ${err.errors.questions.join(' ')}`);
      else setActionError(errorMessage(err));
    } finally {
      setBusyAction(null);
    }
  };

  const unpublish = async () => {
    setBusyAction('unpublish');
    setActionError(null);
    try {
      const updated = await api.unpublishExam(exam.id);
      setData(updated);
      toast.success('Examination moved back to draft. Questions can be edited again.');
    } catch (err) {
      setActionError(errorMessage(err));
      reload();
    } finally {
      setBusyAction(null);
    }
  };

  const regenerateAll = async () => {
    setBusyAction('regenerate-all');
    setActionError(null);
    try {
      const updated = await api.regenerateExam(exam.id);
      setData(updated);
      setRegenerateAllOpen(false);
      toast.success('Gemini regenerated the questions with the same settings.');
    } catch (err) {
      setRegenerateAllOpen(false);
      setActionError(errorMessage(err));
    } finally {
      setBusyAction(null);
    }
  };

  const regenerateOne = async (question: Question) => {
    setBusyAction(`q-${question.id}`);
    setActionError(null);
    try {
      const updated = await api.regenerateQuestion(exam.id, question.id);
      setData(updated);
      toast.success(`Question ${question.position} was regenerated.`);
    } catch (err) {
      setActionError(errorMessage(err));
    } finally {
      setBusyAction(null);
    }
  };

  const deleteQuestion = async () => {
    if (!deletingQ) return;
    setBusyAction('delete-q');
    setActionError(null);
    try {
      const updated = await api.deleteQuestion(exam.id, deletingQ.id);
      setData(updated);
      toast.success('Question removed.');
    } catch (err) {
      setActionError(errorMessage(err));
    } finally {
      setDeletingQ(null);
      setBusyAction(null);
    }
  };

  const deleteExam = async () => {
    setBusyAction('delete-exam');
    try {
      await api.deleteExam(exam.id, exam.attemptCount > 0);
      toast.success('Examination deleted.');
      navigate('/exams', { replace: true });
    } catch (err) {
      setDeleteExamOpen(false);
      setActionError(errorMessage(err));
      reload();
    } finally {
      setBusyAction(null);
    }
  };

  const attempts = attemptsState.data ?? [];

  return (
    <div className="page-stack">
      <Link to="/exams" className="back-link"><ArrowLeft size={16} aria-hidden="true" /> My examinations</Link>

      <PageHeader
        title={exam.title}
        description={(
          <span className="chip-row">
            <ExamStatusBadge status={exam.status} />
            <GenerationBadge mode={exam.generationMode} />
            <Badge tone="neutral">{DIFFICULTY_LABELS[exam.difficulty]}</Badge>
            <span className="muted small">{exam.subjectName ?? 'No subject'} · {pluralize(exam.questionCount, 'question')} · {exam.totalMarks} marks · {exam.durationMinutes} min</span>
          </span>
        )}
        actions={(
          <>
            {exam.status === 'published' ? (
              <Link to={`/exams/${exam.id}/take`} className="btn btn-primary btn-md"><Play size={16} aria-hidden="true" /><span>{exam.attemptCount > 0 ? 'Retake examination' : 'Start examination'}</span></Link>
            ) : (
              <Button icon={Rocket} onClick={() => { setActionError(null); setPublishOpen(true); }} loading={busyAction === 'publish'}>Publish examination</Button>
            )}
            <Button variant="secondary" icon={Settings} onClick={openSettings}>Settings</Button>
          </>
        )}
      />

      {exam.description ? <p className="lead-text">{exam.description}</p> : null}

      {actionError ? <ErrorBanner message={actionError} /> : null}

      {isDraft ? (
        <div className="banner banner-info" role="status">
          <Eye size={18} aria-hidden="true" />
          <div className="banner-body">
            <p><strong>This is a draft.</strong> Review every question below. You can edit, delete, regenerate or add questions, then publish the examination so you can take it. {exam.generationMode === 'ai' ? 'Questions were written by Gemini and checked on the server. ' : 'This examination was created manually. '}Correct answers and explanations are not written here. The AI generates them after the student submits the examination, and they appear on the results page.</p>
          </div>
        </div>
      ) : (
        <div className="banner banner-success" role="status">
          <CheckCircle2 size={18} aria-hidden="true" />
          <div className="banner-body">
            <p><strong>Published {formatDateTime(exam.publishedAt)}.</strong> Questions are locked while the examination is published. {exam.attemptCount === 0 ? 'Because nobody has attempted it yet, you can return it to draft to edit questions.' : 'It has attempts, so it stays published.'}</p>
          </div>
        </div>
      )}

      <div className="draft-toolbar">
        {isDraft ? (
          <>
            <Button variant="secondary" icon={Plus} onClick={() => setQuestionModal({ open: true, initial: null })}>Add question</Button>
            {canRegenerate ? (
              <Button variant="secondary" icon={RefreshCw} onClick={() => { setActionError(null); setRegenerateAllOpen(true); }} loading={busyAction === 'regenerate-all'}>
                Regenerate all with Gemini
              </Button>
            ) : null}
            {exam.generationMode === 'manual' ? <span className="muted small">Manual drafts: add questions yourself or regenerate single questions that came from AI.</span> : null}
          </>
        ) : exam.attemptCount === 0 ? (
          <Button variant="secondary" icon={Undo2} onClick={unpublish} loading={busyAction === 'unpublish'}>Return to draft to edit</Button>
        ) : null}
        <span className="flex-spacer" />
        <Button variant="ghost" icon={Trash2} onClick={() => setDeleteExamOpen(true)}>Delete examination</Button>
      </div>

      {questions.length === 0 ? (
        <div className="card">
          <EmptyState
            icon={FilePlus2}
            title="No questions in this draft"
            description="Add questions manually, or delete this draft and generate questions from your study documents."
            action={<Button icon={Plus} onClick={() => setQuestionModal({ open: true, initial: null })}>Add first question</Button>}
          />
        </div>
      ) : (
        <ol className="question-list">
          {questions.map((q) => {
            const isBusy = busyAction === `q-${q.id}`;
            return (
              <li key={q.id} className="card question-card">
                <div className="question-head">
                  <div className="chip-row">
                    <span className="question-number">Question {q.position}</span>
                    <Badge tone="info">{QUESTION_TYPE_LABELS[q.type]}</Badge>
                    <Badge tone="neutral">{DIFFICULTY_LABELS[q.difficulty]}</Badge>
                    <Badge tone="neutral">{pluralize(q.marks, 'mark')}</Badge>
                    {q.type === 'short_answer' ? <Badge tone={q.gradingMode === 'ai' ? 'info' : 'neutral'}>{q.gradingMode === 'ai' ? 'AI-assisted marking' : 'Keyword marking'}</Badge> : null}
                  </div>
                  {isDraft ? (
                    <div className="row-actions">
                      <button type="button" className="icon-btn" onClick={() => setQuestionModal({ open: true, initial: q })} aria-label={`Edit question ${q.position}`} title="Edit"><Pencil size={16} aria-hidden="true" /></button>
                      <button type="button" className="icon-btn" disabled={isBusy} onClick={() => regenerateOne(q)} aria-label={`Regenerate question ${q.position}`} title={exam.generationMode === 'manual' ? 'Regenerate with AI' : 'Regenerate'}>{isBusy ? <RefreshCw size={16} className="spin" aria-hidden="true" /> : <RefreshCw size={16} aria-hidden="true" />}</button>
                      <button type="button" className="icon-btn icon-btn-danger" onClick={() => setDeletingQ(q)} aria-label={`Delete question ${q.position}`} title="Delete"><Trash2 size={16} aria-hidden="true" /></button>
                    </div>
                  ) : null}
                </div>
                <p className="question-text">{q.questionText}</p>
                {q.type === 'mcq' || q.type === 'true_false' ? (
                  <ul className="option-list">
                    {q.options.map((opt, i) => (
                      <li key={i} className="option-item">
                        <span>{opt}</span>
                      </li>
                    ))}
                  </ul>
                ) : null}
                {q.sourceReference ? <p className="muted small">Source: {q.sourceReference}</p> : null}
              </li>
            );
          })}
        </ol>
      )}

      <section className="card" id="attempts">
        <div className="card-head">
          <h2><ClipboardCheck size={18} aria-hidden="true" /> Attempts and results</h2>
        </div>
        {attemptsState.loading && !attemptsState.data ? <PageLoader label="Loading attempts…" /> : attemptsState.error ? <ErrorBanner message={attemptsState.error} onRetry={attemptsState.reload} /> : attempts.length === 0 ? (
          <p className="muted">No attempts yet. {isDraft ? 'Publish the examination, then take it to see results here.' : 'Start the examination to create your first attempt.'}</p>
        ) : (
          <div className="table-wrap">
            <table className="table">
              <thead>
                <tr><th scope="col">Attempt</th><th scope="col">Status</th><th scope="col">Score</th><th scope="col">Date</th><th scope="col"><span className="sr-only">Actions</span></th></tr>
              </thead>
              <tbody>
                {attempts.map((attempt) => (
                  <tr key={attempt.id}>
                    <td>#{attempt.id}</td>
                    <td><AttemptStatusBadge status={attempt.status} /></td>
                    <td>{attempt.status === 'submitted' ? `${formatPercent(attempt.percentage)} (${attempt.scoreMarks ?? 0}/${attempt.totalMarks})` : '—'}</td>
                    <td>{formatDateTime(attempt.submittedAt ?? attempt.startedAt)}</td>
                    <td>
                      {attempt.status === 'submitted' ? (
                        <Link to={`/results/${attempt.id}`} className="btn btn-secondary btn-sm">Review result</Link>
                      ) : (
                        <Link to={`/exams/${exam.id}/take`} className="btn btn-secondary btn-sm">Resume</Link>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>

      <QuestionFormModal
        open={questionModal.open}
        initial={questionModal.initial}
        exam={exam}
        onClose={() => setQuestionModal({ open: false, initial: null })}
        onSaved={reload}
      />

      {/* Settings modal */}
      <Modal
        open={settingsOpen}
        title="Examination settings"
        onClose={settingsSaving ? () => undefined : () => setSettingsOpen(false)}
        footer={(
          <>
            <Button variant="secondary" onClick={() => setSettingsOpen(false)} disabled={settingsSaving}>Cancel</Button>
            <Button type="submit" form="exam-settings-form" loading={settingsSaving}>Save settings</Button>
          </>
        )}
      >
        {settingsMessage ? <ErrorBanner message={settingsMessage} /> : null}
        <form id="exam-settings-form" onSubmit={saveSettings} noValidate className="form-stack">
          <FormField label="Title" htmlFor="set-title" error={settingsErrors.title}>
            <TextInput id="set-title" value={settings.title} onChange={(e) => setSettings((s) => ({ ...s, title: e.target.value }))} invalid={Boolean(settingsErrors.title)} maxLength={160} />
          </FormField>
          <FormField label="Description" htmlFor="set-description" error={settingsErrors.description} optional>
            <TextArea id="set-description" rows={2} value={settings.description} onChange={(e) => setSettings((s) => ({ ...s, description: e.target.value }))} maxLength={1000} />
          </FormField>
          <FormField label="Subject" htmlFor="set-subject" error={settingsErrors.subjectId}>
            <SelectInput id="set-subject" value={settings.subjectId} onChange={(e) => setSettings((s) => ({ ...s, subjectId: e.target.value ? Number(e.target.value) : '' }))} invalid={Boolean(settingsErrors.subjectId)}>
              <option value="">No subject</option>
              {subjects.map((sub) => <option key={sub.id} value={sub.id}>{sub.name}</option>)}
            </SelectInput>
          </FormField>
          <div className="form-row">
            <FormField label="Difficulty" htmlFor="set-difficulty" error={settingsErrors.difficulty}>
              <SelectInput id="set-difficulty" value={settings.difficulty} onChange={(e) => setSettings((s) => ({ ...s, difficulty: e.target.value as Difficulty }))} invalid={Boolean(settingsErrors.difficulty)}>
                {DIFFICULTIES.map((d) => <option key={d} value={d}>{DIFFICULTY_LABELS[d]}</option>)}
              </SelectInput>
            </FormField>
            <FormField label="Time limit (minutes)" htmlFor="set-duration" error={settingsErrors.durationMinutes}>
              <TextInput id="set-duration" type="number" min={5} max={300} value={settings.durationMinutes} onChange={(e) => setSettings((s) => ({ ...s, durationMinutes: Number(e.target.value) }))} invalid={Boolean(settingsErrors.durationMinutes)} />
            </FormField>
          </div>
          {exam.attemptCount > 0 ? <p className="hint-text">This examination has submitted attempts, so subject, difficulty and time limit are locked.</p> : null}
        </form>
      </Modal>

      <ConfirmDialog
        open={publishOpen}
        tone="primary"
        title="Publish this examination?"
        message={`Publish "${exam.title}" with ${pluralize(questions.length, 'question')} and a ${exam.durationMinutes}-minute time limit? You can still return it to draft as long as nobody has started it.`}
        confirmLabel="Publish examination"
        loading={busyAction === 'publish'}
        onConfirm={publish}
        onCancel={() => setPublishOpen(false)}
      />
      <ConfirmDialog
        open={regenerateAllOpen}
        tone="primary"
        title="Regenerate all questions?"
        message={`Replace all ${pluralize(questions.length, 'question')} with new ones using the same settings (Gemini)? Your edits to the current questions will be lost.`}
        confirmLabel="Regenerate all"
        loading={busyAction === 'regenerate-all'}
        onConfirm={regenerateAll}
        onCancel={() => setRegenerateAllOpen(false)}
      />
      <ConfirmDialog
        open={deletingQ !== null}
        title="Delete this question?"
        message={deletingQ ? `Remove question ${deletingQ.position}? The remaining questions will be renumbered.` : ''}
        confirmLabel="Delete question"
        loading={busyAction === 'delete-q'}
        onConfirm={deleteQuestion}
        onCancel={() => setDeletingQ(null)}
      />
      <ConfirmDialog
        open={deleteExamOpen}
        title="Delete examination?"
        message={exam.attemptCount > 0 ? `"${exam.title}" has ${pluralize(exam.attemptCount, 'submitted attempt')}. Deleting it also removes those attempts and results permanently.` : `Delete "${exam.title}" permanently?`}
        confirmLabel="Delete permanently"
        loading={busyAction === 'delete-exam'}
        onConfirm={deleteExam}
        onCancel={() => setDeleteExamOpen(false)}
      />
    </div>
  );
}
