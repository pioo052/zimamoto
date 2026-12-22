import { useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import {
  AlertCircle, ArrowLeft, CheckCircle2, ClipboardCheck, Clock, Eye, MinusCircle, Play, RotateCcw, Trophy, XCircle,
} from 'lucide-react';
import { useAuth } from '../contexts/AuthContext';
import { useAsync } from '../lib/useAsync';
import { ApiError } from '../lib/errors';
import { DIFFICULTY_LABELS, QUESTION_TYPE_LABELS, formatDateTime, formatDurationLong, formatPercent, pluralize } from '../lib/format';
import type { ResultAnswer } from '../types';
import { Badge, EmptyState, ErrorBanner, PageHeader, PageLoader } from '../components/ui';

type ReviewFilter = 'all' | 'incorrect' | 'unanswered' | 'correct';

function answerStatus(answer: ResultAnswer): { label: string; tone: 'success' | 'danger' | 'warning' | 'neutral'; icon: typeof CheckCircle2 } {
  if (answer.isCorrect === null) return { label: 'Not answered', tone: 'neutral', icon: MinusCircle };
  if (answer.isCorrect) return { label: 'Correct', tone: 'success', icon: CheckCircle2 };
  if (answer.marksAwarded > 0) return { label: 'Partially correct', tone: 'warning', icon: AlertCircle };
  return { label: 'Incorrect', tone: 'danger', icon: XCircle };
}

function matchesFilter(answer: ResultAnswer, filter: ReviewFilter): boolean {
  if (filter === 'all') return true;
  if (filter === 'unanswered') return answer.isCorrect === null;
  if (filter === 'correct') return answer.isCorrect === true;
  return answer.isCorrect === false;
}

export function ResultsPage() {
  const { attemptId } = useParams();
  const id = Number(attemptId);
  const { api } = useAuth();
  const [filter, setFilter] = useState<ReviewFilter>('all');

  const { data: result, loading, error, reload } = useAsync(async () => {
    if (!Number.isInteger(id) || id <= 0) throw new ApiError(404, 'Result not found.');
    return api.getResult(id);
  }, [api, id]);

  if (loading && !result) return <PageLoader label="Loading your result…" />;

  if (error && !result) {
    return (
      <div className="page-stack">
        <ErrorBanner message={error} onRetry={reload} />
        <div className="card">
          <EmptyState
            icon={ClipboardCheck}
            title="Result not available"
            description="This result may not exist, or the examination attempt has not been submitted yet."
            action={<Link to="/exams" className="btn btn-primary btn-md">Go to my examinations</Link>}
          />
        </div>
      </div>
    );
  }
  if (!result) return null;

  const { attempt, exam, answers } = result;
  const examTitle = exam?.title ?? attempt.examTitle ?? 'Examination';
  const subjectName = exam?.subjectName ?? attempt.subjectName ?? 'General';
  const failedCount = answers.filter((a) => a.isCorrect === false).length;
  const filtered = answers.filter((a) => matchesFilter(a, filter));
  const percentClass = result.percentage >= 75 ? 'score-high' : result.percentage >= 50 ? 'score-mid' : 'score-low';

  return (
    <div className="page-stack">
      <Link to="/exams" className="back-link"><ArrowLeft size={16} aria-hidden="true" /> My examinations</Link>

      <PageHeader
        title={examTitle}
        description={(
          <span className="chip-row">
            <Badge tone="neutral">{subjectName}</Badge>
            <span className="muted small">Submitted {formatDateTime(attempt.submittedAt)}</span>
            {exam ? <Badge tone="neutral">{DIFFICULTY_LABELS[exam.difficulty]}</Badge> : null}
            {exam ? exam.generationMode === 'ai' ? <Badge tone="info">AI-generated questions</Badge> : <Badge tone="neutral">Manual examination</Badge> : null}
          </span>
        )}
        actions={(
          <>
            {exam && exam.status === 'published' ? (
              <Link to={`/exams/${exam.id}/take`} className="btn btn-primary btn-md"><RotateCcw size={16} aria-hidden="true" /><span>Retake examination</span></Link>
            ) : null}
            {exam ? <Link to={`/exams/${exam.id}/edit`} className="btn btn-secondary btn-md"><Eye size={16} aria-hidden="true" /><span>View examination</span></Link> : null}
          </>
        )}
      />

      <section className="card result-summary">
        <div className={`score-block ${percentClass}`}>
          <div className="score-ring" role="img" aria-label={`Score ${formatPercent(result.percentage)}`}>
            <Trophy size={22} aria-hidden="true" />
            <span className="score-big">{formatPercent(result.percentage)}</span>
          </div>
          <p className="muted small">Marks obtained</p>
          <p className="score-marks"><strong>{result.scoreMarks}</strong> / {result.totalMarks}</p>
        </div>
        <div className="result-summary-body">
          <h2>Performance summary</h2>
          <p className="result-feedback">{result.feedback}</p>
          <dl className="result-stats">
            <div><dt>Correct</dt><dd className="text-success">{result.correctCount}</dd></div>
            <div><dt>Incorrect</dt><dd className="text-danger">{result.incorrectCount}</dd></div>
            <div><dt>Unanswered</dt><dd>{result.unansweredCount}</dd></div>
            <div><dt>Time taken</dt><dd>{result.timeTakenSeconds !== null ? formatDurationLong(result.timeTakenSeconds) : '—'}</dd></div>
            <div><dt>Time limit</dt><dd>{exam ? `${exam.durationMinutes} min` : '—'}</dd></div>
            <div><dt>Questions</dt><dd>{answers.length}</dd></div>
          </dl>
          {result.gradingNote ? (
            <div className="banner banner-info" role="note">
              <ClipboardCheck size={18} aria-hidden="true" />
              <div className="banner-body"><p>{result.gradingNote}</p></div>
            </div>
          ) : null}
          <p className="hint-text">Official results are calculated and stored by the Zimamoto server. Short-answer questions marked with AI assistance are labelled below.</p>
        </div>
      </section>

      <section className="card">
        <div className="card-head">
          <h2><ClipboardCheck size={18} aria-hidden="true" /> Review your answers</h2>
          <div className="segmented" role="group" aria-label="Filter answers">
            {([
              ['all', `All (${answers.length})`],
              ['incorrect', `Incorrect (${failedCount})`],
              ['unanswered', `Unanswered (${result.unansweredCount})`],
              ['correct', `Correct (${result.correctCount})`],
            ] as Array<[ReviewFilter, string]>).map(([value, label]) => (
              <button key={value} type="button" className={`segmented-btn ${filter === value ? 'segmented-active' : ''}`} aria-pressed={filter === value} onClick={() => setFilter(value)}>{label}</button>
            ))}
          </div>
        </div>

        {filtered.length === 0 ? (
          <p className="muted">No questions in this category.</p>
        ) : (
          <ol className="review-list">
            {filtered.map((answer) => {
              const status = answerStatus(answer);
              const StatusIcon = status.icon;
              const isChoice = answer.type === 'mcq' || answer.type === 'true_false';
              return (
                <li key={answer.questionId} className="review-card">
                  <div className="question-head">
                    <div className="chip-row">
                      <span className="question-number">Question {answer.position}</span>
                      <Badge tone="info">{QUESTION_TYPE_LABELS[answer.type]}</Badge>
                      <Badge tone={status.tone}><StatusIcon size={13} aria-hidden="true" /> {status.label}</Badge>
                      <Badge tone="neutral">{answer.marksAwarded} / {answer.maxMarks} marks</Badge>
                      {answer.type === 'short_answer' ? (
                        <Badge tone={answer.gradingMode === 'ai' ? 'info' : 'neutral'}>{answer.gradingMode === 'ai' ? 'AI-assisted marking' : 'Keyword marking'}</Badge>
                      ) : (
                        <Badge tone="neutral">Auto-graded</Badge>
                      )}
                    </div>
                  </div>
                  <p className="question-text">{answer.questionText}</p>

                  {isChoice ? (
                    <ul className="option-list review-options">
                      {answer.options.map((option, i) => {
                        const correct = option === answer.correctAnswer;
                        const chosen = answer.userAnswer === option;
                        const chosenWrong = chosen && !correct;
                        return (
                          <li key={i} className={`option-item ${correct ? 'option-correct' : ''} ${chosenWrong ? 'option-wrong' : ''}`}>
                            {correct ? <CheckCircle2 size={16} aria-hidden="true" /> : chosenWrong ? <XCircle size={16} aria-hidden="true" /> : <span className="option-placeholder" aria-hidden="true" />}
                            <span>{option}</span>
                            <span className="option-tags">
                              {chosen ? <Badge tone={chosenWrong ? 'danger' : 'success'}>Your answer</Badge> : null}
                              {correct ? <Badge tone="success">Correct answer</Badge> : null}
                            </span>
                          </li>
                        );
                      })}
                      {answer.userAnswer === null ? <li className="option-item muted">You did not answer this question.</li> : null}
                    </ul>
                  ) : (
                    <div className="answer-compare">
                      <div className={`answer-box ${answer.isCorrect === false && answer.marksAwarded === 0 ? 'answer-box-wrong' : ''}`}>
                        <h4>Your answer</h4>
                        <p className="pre-line">{answer.userAnswer ?? 'You did not answer this question.'}</p>
                      </div>
                      <div className="answer-box answer-box-correct">
                        <h4>{answer.type === 'short_answer' ? 'Model answer' : 'Correct answer'}</h4>
                        <p className="pre-line">{answer.correctAnswer}</p>
                      </div>
                    </div>
                  )}
                  {answer.type === 'true_false' ? (
                    <p className="answer-line"><strong>Correct answer:</strong> {answer.correctAnswer}{answer.userAnswer === null ? ' · You did not answer this question.' : ''}</p>
                  ) : null}

                  {answer.feedback ? (
                    <div className="explanation-box feedback-box">
                      <strong>Marker feedback:</strong> {answer.feedback}
                    </div>
                  ) : null}
                  <div className="explanation-box">
                    <strong>{answer.type === 'short_answer' ? 'Correct reasoning / marking guide:' : 'Explanation:'}</strong> {answer.explanation}
                  </div>
                  {answer.sourceReference ? <p className="muted small">Source: {answer.sourceReference}</p> : null}
                </li>
              );
            })}
          </ol>
        )}
      </section>

      <div className="form-actions">
        <Link to="/exams" className="btn btn-secondary btn-md"><ArrowLeft size={16} aria-hidden="true" /><span>Back to examinations</span></Link>
        {exam && exam.status === 'published' ? (
          <Link to={`/exams/${exam.id}/take`} className="btn btn-primary btn-md"><Play size={16} aria-hidden="true" /><span>Retake examination</span></Link>
        ) : null}
        <Link to="/" className="btn btn-ghost btn-md">Go to dashboard</Link>
      </div>
      <p className="muted small result-foot">{pluralize(answers.length, 'question')} reviewed · <Clock size={13} aria-hidden="true" /> {formatDateTime(attempt.submittedAt)}</p>
    </div>
  );
}
