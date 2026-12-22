import { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import {
  AlertTriangle, ArrowLeft, ArrowRight, Check, CheckCircle2, Clock, Flag, Loader2, RefreshCw, Save, Send, XCircle,
} from 'lucide-react';
import { useAuth } from '../contexts/AuthContext';
import { useToast } from '../contexts/ToastContext';
import { ApiError, errorMessage } from '../lib/errors';
import { formatClock, formatDateTime, parseUtc, pluralize, QUESTION_TYPE_LABELS } from '../lib/format';
import type { Attempt, AttemptQuestion } from '../types';
import { Badge, Button, ConfirmDialog, ErrorBanner, PageLoader, TextArea } from '../components/ui';

type SaveState = 'idle' | 'saving' | 'saved' | 'error';

export function TakeExamPage() {
  const { examId: examIdParam } = useParams();
  const examId = Number(examIdParam);
  const { api } = useAuth();
  const toast = useToast();
  const navigate = useNavigate();

  const [attempt, setAttempt] = useState<Attempt | null>(null);
  const [questions, setQuestions] = useState<AttemptQuestion[]>([]);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [answers, setAnswers] = useState<Record<string, string>>({});
  const [currentIndex, setCurrentIndex] = useState(0);
  const [flagged, setFlagged] = useState<number[]>([]);
  const [remaining, setRemaining] = useState(0);
  const [saveState, setSaveState] = useState<SaveState>('idle');
  const [saveError, setSaveError] = useState<string | null>(null);
  const [savedAt, setSavedAt] = useState<string | null>(null);
  const [submitError, setSubmitError] = useState<string | null>(null);
  const [confirmOpen, setConfirmOpen] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [announcement, setAnnouncement] = useState('');

  const answersRef = useRef<Record<string, string>>({});
  const indexRef = useRef(0);
  const flaggedRef = useRef<number[]>([]);
  const deadlineRef = useRef(0);
  const attemptIdRef = useRef<number | null>(null);
  const submittingRef = useRef(false);
  const saveSeqRef = useRef(0);
  const textTimerRef = useRef<number | null>(null);
  const pendingTextRef = useRef<{ qid: number; value: string } | null>(null);
  const warnedRef = useRef({ five: false, one: false, end: false });
  const headingRef = useRef<HTMLHeadingElement>(null);
  const moveFocusRef = useRef(false);

  /* ---------- load / start or resume the attempt ---------- */
  useEffect(() => {
    let cancelled = false;
    (async () => {
      if (!Number.isInteger(examId) || examId <= 0) {
        setLoadError('Examination not found.');
        setLoading(false);
        return;
      }
      try {
        const started = await api.startAttempt(examId);
        if (cancelled) return;
        if (started.status === 'submitted' || !started.questions || started.questions.length === 0) {
          navigate(`/results/${started.id}`, { replace: true });
          return;
        }
        const secs = started.remainingSeconds ?? Math.max(0, Math.ceil(((parseUtc(started.expiresAt)?.getTime() ?? Date.now()) - Date.now()) / 1000));
        setAttempt(started);
        setQuestions(started.questions);
        const drafts = { ...started.draftAnswers };
        answersRef.current = drafts;
        setAnswers(drafts);
        const startIndex = Math.min(Math.max(0, started.currentIndex), started.questions.length - 1);
        indexRef.current = startIndex;
        setCurrentIndex(startIndex);
        const startFlagged = started.flagged ?? [];
        flaggedRef.current = startFlagged;
        setFlagged(startFlagged);
        deadlineRef.current = Date.now() + secs * 1000;
        setRemaining(secs);
        attemptIdRef.current = started.id;
        setLoading(false);
      } catch (err) {
        if (cancelled) return;
        setLoadError(err instanceof ApiError && err.status === 404 ? 'Examination not found.' : errorMessage(err));
        setLoading(false);
      }
    })();
    return () => { cancelled = true; };
  }, [api, examId, navigate]);

  /* ---------- submit ---------- */
  const doSubmit = useCallback(async (auto: boolean) => {
    const id = attemptIdRef.current;
    if (id === null || submittingRef.current) return;
    submittingRef.current = true;
    setSubmitting(true);
    setSubmitError(null);
    setConfirmOpen(false);
    if (textTimerRef.current !== null) {
      window.clearTimeout(textTimerRef.current);
      textTimerRef.current = null;
    }
    pendingTextRef.current = null;
    try {
      const finalAnswers: Record<number, string> = {};
      for (const [key, value] of Object.entries(answersRef.current)) {
        if (value && value.trim() !== '') finalAnswers[Number(key)] = value;
      }
      const result = await api.submitAttempt(id, finalAnswers);
      navigate(`/results/${result.attempt.id}`, { replace: true });
    } catch (err) {
      submittingRef.current = false;
      setSubmitting(false);
      if (err instanceof ApiError && err.code === 'ATTEMPT_ALREADY_SUBMITTED') {
        navigate(`/results/${id}`, { replace: true });
        return;
      }
      setSubmitError(auto ? `Time is up, but the automatic submission failed: ${errorMessage(err)} Your answers are kept on the server. Submit again.` : errorMessage(err));
    }
  }, [api, navigate]);

  /* ---------- timer ---------- */
  useEffect(() => {
    if (!attempt || loading) return;
    const tick = () => {
      const secs = Math.max(0, Math.ceil((deadlineRef.current - Date.now()) / 1000));
      setRemaining((prev) => (prev === secs ? prev : secs));
      if (secs <= 300 && secs > 60 && !warnedRef.current.five) {
        warnedRef.current.five = true;
        setAnnouncement('Five minutes remaining.');
      }
      if (secs <= 60 && secs > 0 && !warnedRef.current.one) {
        warnedRef.current.one = true;
        setAnnouncement('One minute remaining.');
      }
      if (secs <= 0 && !warnedRef.current.end) {
        warnedRef.current.end = true;
        setAnnouncement('Time is up. Submitting your examination.');
        void doSubmit(true);
      }
    };
    tick();
    const interval = window.setInterval(tick, 500);
    return () => window.clearInterval(interval);
  }, [attempt, loading, doSubmit]);

  /* ---------- warn before leaving the page ---------- */
  useEffect(() => {
    if (!attempt) return;
    const handler = (event: BeforeUnloadEvent) => {
      if (!submittingRef.current) {
        event.preventDefault();
        event.returnValue = '';
      }
    };
    window.addEventListener('beforeunload', handler);
    return () => window.removeEventListener('beforeunload', handler);
  }, [attempt]);

  /* ---------- flush pending text on unmount ---------- */
  useEffect(() => () => {
    if (textTimerRef.current !== null) window.clearTimeout(textTimerRef.current);
    const pending = pendingTextRef.current;
    const id = attemptIdRef.current;
    if (pending && id !== null && !submittingRef.current) {
      const value = pending.value.trim() === '' ? null : pending.value;
      void api.saveAnswer(id, pending.qid, { answer: value }).catch(() => undefined);
    }
  }, [api]);

  /* ---------- autosave ---------- */
  const persist = useCallback(async (questionId: number, payload: { answer?: string | null; currentIndex?: number; flagged?: number[] }) => {
    const id = attemptIdRef.current;
    if (id === null) return;
    const seq = ++saveSeqRef.current;
    setSaveState('saving');
    setSaveError(null);
    try {
      const res = await api.saveAnswer(id, questionId, payload);
      if (seq === saveSeqRef.current) {
        setSaveState('saved');
        setSavedAt(res.savedAt);
      }
    } catch (err) {
      if (err instanceof ApiError && (err.code === 'ATTEMPT_EXPIRED' || err.code === 'ATTEMPT_ALREADY_SUBMITTED')) {
        if (err.code === 'ATTEMPT_EXPIRED') toast.info('Time is up. Your examination was submitted automatically.');
        submittingRef.current = true;
        navigate(`/results/${id}`, { replace: true });
        return;
      }
      if (seq === saveSeqRef.current) {
        setSaveState('error');
        setSaveError(errorMessage(err));
      }
    }
  }, [api, navigate, toast]);

  const currentQuestion = questions[currentIndex];
  const currentKey = currentQuestion ? String(currentQuestion.id) : '';
  const currentAnswer = answers[currentKey] ?? '';

  const selectAnswer = (questionId: number, value: string) => {
    const next = { ...answersRef.current, [String(questionId)]: value };
    answersRef.current = next;
    setAnswers(next);
    void persist(questionId, { answer: value, currentIndex: indexRef.current, flagged: flaggedRef.current });
  };

  const onTextChange = (questionId: number, value: string) => {
    const next = { ...answersRef.current, [String(questionId)]: value };
    answersRef.current = next;
    setAnswers(next);
    pendingTextRef.current = { qid: questionId, value };
    if (textTimerRef.current !== null) window.clearTimeout(textTimerRef.current);
    textTimerRef.current = window.setTimeout(() => {
      textTimerRef.current = null;
      pendingTextRef.current = null;
      void persist(questionId, {
        answer: value.trim() === '' ? null : value,
        currentIndex: indexRef.current,
        flagged: flaggedRef.current,
      });
    }, 700);
  };

  const flushText = (questionId: number, value: string) => {
    if (textTimerRef.current === null) return;
    window.clearTimeout(textTimerRef.current);
    textTimerRef.current = null;
    pendingTextRef.current = null;
    void persist(questionId, { answer: value.trim() === '' ? null : value, currentIndex: indexRef.current, flagged: flaggedRef.current });
  };

  const clearAnswer = () => {
    if (!currentQuestion) return;
    if (textTimerRef.current !== null) {
      window.clearTimeout(textTimerRef.current);
      textTimerRef.current = null;
      pendingTextRef.current = null;
    }
    const next = { ...answersRef.current };
    delete next[currentKey];
    answersRef.current = next;
    setAnswers(next);
    void persist(currentQuestion.id, { answer: null, currentIndex: indexRef.current, flagged: flaggedRef.current });
  };

  const goTo = (index: number) => {
    if (index < 0 || index >= questions.length) return;
    if (index === indexRef.current) return;
    indexRef.current = index;
    moveFocusRef.current = true;
    setCurrentIndex(index);
    const target = questions[index];
    void persist(target.id, { currentIndex: index, flagged: flaggedRef.current });
  };

  const toggleFlag = () => {
    if (!currentQuestion) return;
    const next = flaggedRef.current.includes(currentQuestion.id)
      ? flaggedRef.current.filter((id) => id !== currentQuestion.id)
      : [...flaggedRef.current, currentQuestion.id];
    flaggedRef.current = next;
    setFlagged(next);
    void persist(currentQuestion.id, { currentIndex: indexRef.current, flagged: next });
  };

  const retrySave = () => {
    if (!currentQuestion) return;
    const value = answersRef.current[currentKey] ?? '';
    void persist(currentQuestion.id, { answer: value.trim() === '' ? null : value, currentIndex: indexRef.current, flagged: flaggedRef.current });
  };

  useEffect(() => {
    if (moveFocusRef.current && currentIndex >= 0) {
      moveFocusRef.current = false;
      headingRef.current?.focus();
    }
  }, [currentIndex]);

  /* ---------- render ---------- */
  if (loading) return <PageLoader label="Preparing your examination…" />;
  if (loadError || !attempt || !currentQuestion) {
    return (
      <div className="page-stack narrow">
        <ErrorBanner message={loadError ?? 'This examination could not be opened.'} />
        <div className="form-actions">
          <Link to="/exams" className="btn btn-secondary btn-md"><ArrowLeft size={16} aria-hidden="true" /><span>Back to examinations</span></Link>
          <Button variant="secondary" icon={RefreshCw} onClick={() => window.location.reload()}>Try again</Button>
        </div>
      </div>
    );
  }

  const answeredCount = questions.filter((q) => (answers[String(q.id)] ?? '').trim() !== '').length;
  const unansweredCount = questions.length - answeredCount;
  const isFlagged = flagged.includes(currentQuestion.id);
  const timeLow = remaining <= 60;
  const timeMid = remaining <= 300 && !timeLow;
  const progressPct = Math.round(((currentIndex + 1) / questions.length) * 100);
  const examTitle = attempt.exam?.title ?? attempt.examTitle ?? 'Examination';
  const confirmParts = [`You answered ${answeredCount} of ${questions.length} questions.`];
  if (unansweredCount > 0) confirmParts.push(`${pluralize(unansweredCount, 'question')} ${unansweredCount === 1 ? 'is' : 'are'} still unanswered.`);
  if (flagged.length > 0) confirmParts.push(`${pluralize(flagged.length, 'question')} ${flagged.length === 1 ? 'is' : 'are'} flagged for review.`);
  confirmParts.push('After you submit you cannot change your answers.');

  return (
    <div className="exam-workspace">
      <header className="card exam-header">
        <div className="exam-header-main">
          <p className="eyebrow">Examination in progress</p>
          <h1>{examTitle}</h1>
          <p className="muted small">{attempt.exam?.subjectName ?? attempt.subjectName ?? 'General'} · {pluralize(questions.length, 'question')} · {attempt.totalMarks} marks</p>
        </div>
        <div className="exam-header-stats">
          <div className={`exam-timer ${timeLow ? 'exam-timer-low' : timeMid ? 'exam-timer-mid' : ''}`} role="timer" aria-label={`Time remaining: ${formatClock(remaining)}`}>
            <Clock size={18} aria-hidden="true" />
            <span className="exam-timer-value">{formatClock(remaining)}</span>
            <span className="exam-timer-label">remaining</span>
          </div>
          <div className="exam-progress-text">Answered <strong>{answeredCount}</strong> of {questions.length}</div>
        </div>
      </header>

      <div className="sr-only" aria-live="assertive">{announcement}</div>
      <div className="sr-only" aria-live="polite">{saveState === 'saved' ? 'Answer saved.' : saveState === 'saving' ? 'Saving answer.' : saveState === 'error' ? 'Answer could not be saved.' : ''}</div>

      {submitError ? (
        <div className="banner banner-error" role="alert">
          <AlertTriangle size={18} aria-hidden="true" />
          <div className="banner-body">
            <p>{submitError}</p>
            <Button variant="secondary" size="sm" icon={Send} onClick={() => void doSubmit(true)} loading={submitting}>Submit examination now</Button>
          </div>
        </div>
      ) : null}

      <div className="exam-grid">
        <aside className="card exam-nav" aria-label="Question navigation">
          <h2 className="exam-nav-title">Questions</h2>
          <div className="exam-nav-grid">
            {questions.map((q, i) => {
              const answered = (answers[String(q.id)] ?? '').trim() !== '';
              const isFlag = flagged.includes(q.id);
              const isCurrent = i === currentIndex;
              return (
                <button
                  key={q.id}
                  type="button"
                  className={`exam-nav-btn ${isCurrent ? 'exam-nav-current' : ''} ${answered ? 'exam-nav-answered' : ''} ${isFlag ? 'exam-nav-flagged' : ''}`}
                  onClick={() => goTo(i)}
                  aria-current={isCurrent ? 'true' : undefined}
                  aria-label={`Question ${i + 1}${answered ? ', answered' : ', not answered'}${isFlag ? ', flagged for review' : ''}${isCurrent ? ', current question' : ''}`}
                >
                  {i + 1}
                  {answered ? <Check size={12} className="exam-nav-check" aria-hidden="true" /> : null}
                  {isFlag ? <Flag size={11} className="exam-nav-flag" aria-hidden="true" /> : null}
                </button>
              );
            })}
          </div>
          <ul className="exam-legend">
            <li><span className="legend-dot legend-answered" aria-hidden="true" /> Answered ({answeredCount})</li>
            <li><span className="legend-dot" aria-hidden="true" /> Not answered ({unansweredCount})</li>
            <li><span className="legend-flag" aria-hidden="true" /> Flagged ({flagged.length})</li>
          </ul>
          <Button icon={Send} onClick={() => setConfirmOpen(true)} loading={submitting} className="btn-block">Submit examination</Button>
        </aside>

        <section className="card exam-question" aria-label={`Question ${currentIndex + 1} of ${questions.length}`}>
          <div className="exam-question-meta">
            <div className="chip-row">
              <span className="question-number">Question {currentIndex + 1} of {questions.length}</span>
              <Badge tone="info">{QUESTION_TYPE_LABELS[currentQuestion.type]}</Badge>
              <Badge tone="neutral">{pluralize(currentQuestion.marks, 'mark')}</Badge>
            </div>
            <button
              type="button"
              className={`btn btn-ghost btn-sm flag-btn ${isFlagged ? 'flag-btn-active' : ''}`}
              onClick={toggleFlag}
              aria-pressed={isFlagged}
            >
              <Flag size={15} aria-hidden="true" />
              <span>{isFlagged ? 'Flagged for review' : 'Flag for review'}</span>
            </button>
          </div>

          <div className="exam-progress-bar" aria-hidden="true"><div style={{ width: `${progressPct}%` }} /></div>

          <h2 className="exam-question-text" ref={headingRef} tabIndex={-1}>{currentQuestion.questionText}</h2>

          {currentQuestion.type === 'mcq' || currentQuestion.type === 'true_false' ? (
            <fieldset className="option-fieldset">
              <legend className="sr-only">Choose one answer</legend>
              {currentQuestion.options.map((option, i) => {
                const selected = currentAnswer === option;
                return (
                  <label key={i} className={`option-choice ${selected ? 'option-choice-selected' : ''}`}>
                    <input
                      type="radio"
                      name={`question-${currentQuestion.id}`}
                      value={option}
                      checked={selected}
                      onChange={() => selectAnswer(currentQuestion.id, option)}
                    />
                    <span className="option-choice-letter" aria-hidden="true">{String.fromCharCode(65 + i)}</span>
                    <span className="option-choice-text">{option}</span>
                  </label>
                );
              })}
            </fieldset>
          ) : (
            <div className="field">
              <label htmlFor={`answer-${currentQuestion.id}`} className="field-label">Your answer</label>
              <TextArea
                id={`answer-${currentQuestion.id}`}
                rows={6}
                value={currentAnswer}
                onChange={(e) => onTextChange(currentQuestion.id, e.target.value)}
                onBlur={(e) => flushText(currentQuestion.id, e.target.value)}
                placeholder="Write your answer in full sentences…"
                maxLength={5000}
              />
              <p className="field-hint">{currentAnswer.trim().length.toLocaleString()} / 5000 characters. Short-answer questions are marked after submission (with AI assistance when available, otherwise with rule-based keyword matching).</p>
            </div>
          )}

          <div className="exam-question-foot">
            <div className="save-status" role="status" aria-live="off">
              {saveState === 'saving' ? <><Loader2 size={15} className="spin" aria-hidden="true" /><span>Saving…</span></> : null}
              {saveState === 'saved' ? <><CheckCircle2 size={15} aria-hidden="true" /><span>Saved {savedAt ? formatDateTime(savedAt) : ''}</span></> : null}
              {saveState === 'idle' ? <><Save size={15} aria-hidden="true" /><span>Answers save automatically as you go.</span></> : null}
              {saveState === 'error' ? (
                <span className="save-error">
                  <XCircle size={15} aria-hidden="true" /> {saveError ?? 'Could not save.'} Your answer is on this screen only. <button type="button" className="text-btn" onClick={retrySave}>Retry save</button>
                </span>
              ) : null}
            </div>
            {currentAnswer !== '' ? (
              <button type="button" className="text-btn" onClick={clearAnswer}>Clear answer</button>
            ) : null}
          </div>

          <div className="exam-controls">
            <Button variant="secondary" icon={ArrowLeft} onClick={() => goTo(currentIndex - 1)} disabled={currentIndex === 0}>Previous</Button>
            <span className="flex-spacer" />
            {currentIndex < questions.length - 1 ? (
              <Button icon={ArrowRight} onClick={() => goTo(currentIndex + 1)}>Next</Button>
            ) : (
              <Button icon={Send} onClick={() => setConfirmOpen(true)} loading={submitting}>Submit examination</Button>
            )}
          </div>
        </section>
      </div>

      <ConfirmDialog
        open={confirmOpen}
        tone="primary"
        title="Submit your examination?"
        message={confirmParts.join(' ')}
        confirmLabel="Submit examination"
        cancelLabel="Keep working"
        loading={submitting}
        onConfirm={() => void doSubmit(false)}
        onCancel={() => setConfirmOpen(false)}
      />
    </div>
  );
}
