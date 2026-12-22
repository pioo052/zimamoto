import { Link } from 'react-router-dom';
import {
  Activity as ActivityIcon, ArrowRight, BookOpen, ClipboardCheck, FileText, NotebookPen, Plus, Sparkles, Target, TrendingUp, Upload,
} from 'lucide-react';
import { useAuth } from '../contexts/AuthContext';
import { useAsync } from '../lib/useAsync';
import { formatPercent, formatRelative, pluralize, truncate } from '../lib/format';
import { EmptyState, ErrorBanner, PageHeader, PageLoader, StatCard } from '../components/ui';
import { ExamStatusBadge, GenerationBadge } from '../components/status';

export function DashboardPage() {
  const { api, user } = useAuth();
  const { data, loading, error, reload } = useAsync(() => api.getDashboard(), [api]);

  if (loading && !data) return <PageLoader label="Loading your dashboard…" />;
  if (error && !data) return <ErrorBanner message={error} onRetry={reload} />;
  if (!data) return null;

  const { counts, analytics } = data;
  const firstName = user?.name.split(' ')[0] ?? 'Student';
  const isFresh = counts.subjects === 0 && counts.documents === 0 && counts.exams === 0;

  return (
    <div className="page-stack">
      <PageHeader
        title={`Welcome back, ${firstName}`}
        description="Here is your study and examination overview."
        actions={<Link to="/generate" className="btn btn-primary btn-md"><Sparkles size={16} aria-hidden="true" /><span>Generate examination</span></Link>}
      />

      {error ? <ErrorBanner message={error} onRetry={reload} /> : null}

      <section className="stat-grid" aria-label="Overview">
        <StatCard icon={BookOpen} label="Active subjects" value={counts.subjects} />
        <StatCard icon={Upload} label="Study documents" value={counts.documents} />
        <StatCard icon={FileText} label="Examinations" value={counts.exams} hint={`${counts.publishedExams} published · ${counts.draftExams} draft`} />
        <StatCard icon={ClipboardCheck} label="Completed attempts" value={counts.completedAttempts} />
        <StatCard icon={Target} label="Average score" value={formatPercent(data.averagePercentage)} hint={counts.completedAttempts > 0 ? `From ${pluralize(counts.completedAttempts, 'submitted attempt')}` : 'No results yet'} />
      </section>

      {isFresh ? (
        <section className="card onboarding-card">
          <h2>Set up your first subject</h2>
          <p className="muted">Create a subject, add your lecture notes, then generate a practice examination from your own material.</p>
          <div className="onboarding-actions">
            <Link to="/subjects?new=1" className="btn btn-primary btn-md"><Plus size={16} aria-hidden="true" /><span>Create subject</span></Link>
            <Link to="/upload" className="btn btn-secondary btn-md"><Upload size={16} aria-hidden="true" /><span>Upload notes</span></Link>
            <Link to="/generate" className="btn btn-secondary btn-md"><Sparkles size={16} aria-hidden="true" /><span>Generate exam</span></Link>
          </div>
        </section>
      ) : null}

      <div className="dashboard-grid">
        <section className="card analytics-card">
          <div className="card-head">
            <h2><TrendingUp size={18} aria-hidden="true" /> Performance overview</h2>
          </div>
          {counts.completedAttempts === 0 ? (
            <EmptyState
              icon={TrendingUp}
              title="No performance data yet"
              description="Complete a published examination and your real scores, weak areas and revision priorities will appear here."
              action={<Link to="/exams" className="btn btn-secondary btn-md">View examinations</Link>}
            />
          ) : (
            <>
              <p className="analytics-headline">{analytics.headline}</p>
              {analytics.insights.length > 0 ? (
                <ul className="insight-list">
                  {analytics.insights.map((line, i) => <li key={i}>{line}</li>)}
                </ul>
              ) : null}
              {analytics.priorities.length > 0 ? (
                <div className="priority-box">
                  <h3>Recommended revision priorities</h3>
                  <ol>
                    {analytics.priorities.map((line, i) => <li key={i}>{line}</li>)}
                  </ol>
                </div>
              ) : null}
              <p className="hint-text">These insights are calculated by rules from your stored results on the server. They are not written by AI.</p>
            </>
          )}
        </section>

        <section className="card">
          <div className="card-head">
            <h2><BookOpen size={18} aria-hidden="true" /> Subject performance</h2>
            <Link to="/subjects" className="text-link">All subjects <ArrowRight size={14} aria-hidden="true" /></Link>
          </div>
          {data.subjectPerformance.length === 0 ? (
            <p className="muted">No subject results yet. Your average per subject appears after you submit an examination.</p>
          ) : (
            <ul className="bar-list">
              {data.subjectPerformance.map((s) => (
                <li key={`${s.subjectId}-${s.subjectName}`}>
                  <div className="bar-list-head">
                    <span className="bar-list-name">{s.subjectId ? <Link to={`/subjects/${s.subjectId}`}>{s.subjectName}</Link> : s.subjectName}</span>
                    <span className="bar-list-value">{formatPercent(s.averagePercentage)} <small>({s.attempts})</small></span>
                  </div>
                  <div className="progress" role="img" aria-label={`${s.subjectName}: average ${formatPercent(s.averagePercentage)}`}>
                    <div className={`progress-fill ${s.averagePercentage < 60 ? 'progress-low' : s.averagePercentage >= 75 ? 'progress-high' : ''}`} style={{ width: `${Math.max(2, Math.min(100, s.averagePercentage))}%` }} />
                  </div>
                </li>
              ))}
            </ul>
          )}
        </section>
      </div>

      <div className="dashboard-grid">
        <section className="card">
          <div className="card-head">
            <h2><ClipboardCheck size={18} aria-hidden="true" /> Recent results</h2>
            <Link to="/exams" className="text-link">All examinations <ArrowRight size={14} aria-hidden="true" /></Link>
          </div>
          {data.recentResults.length === 0 ? (
            <EmptyState icon={ClipboardCheck} title="No results yet" description="Take a published examination to see your scores and feedback here." />
          ) : (
            <ul className="row-list">
              {data.recentResults.map((attempt) => (
                <li key={attempt.id} className="row-item">
                  <div className="row-main">
                    <Link to={`/results/${attempt.id}`} className="row-title">{attempt.examTitle ?? 'Examination'}</Link>
                    <span className="row-sub">{attempt.subjectName ?? 'General'} · {formatRelative(attempt.submittedAt)}</span>
                  </div>
                  <div className="row-side">
                    <span className="score-pill">{formatPercent(attempt.percentage)}</span>
                    <Link to={`/results/${attempt.id}`} className="btn btn-ghost btn-sm">Review</Link>
                  </div>
                </li>
              ))}
            </ul>
          )}
        </section>

        <section className="card">
          <div className="card-head">
            <h2><FileText size={18} aria-hidden="true" /> Recent examinations</h2>
            <Link to="/exams" className="text-link">Manage <ArrowRight size={14} aria-hidden="true" /></Link>
          </div>
          {data.recentExams.length === 0 ? (
            <EmptyState
              icon={FileText}
              title="No examinations yet"
              description="Generate a practice examination from your notes, or create a manual draft."
              action={<Link to="/generate" className="btn btn-secondary btn-md"><Sparkles size={16} aria-hidden="true" /><span>Generate exam</span></Link>}
            />
          ) : (
            <ul className="row-list">
              {data.recentExams.map((exam) => (
                <li key={exam.id} className="row-item">
                  <div className="row-main">
                    <Link to={`/exams/${exam.id}/edit`} className="row-title">{exam.title}</Link>
                    <span className="row-sub">{exam.subjectName ?? 'General'} · {pluralize(exam.questionCount, 'question')} · {exam.durationMinutes} min</span>
                  </div>
                  <div className="row-side">
                    <ExamStatusBadge status={exam.status} />
                    <GenerationBadge mode={exam.generationMode} />
                  </div>
                </li>
              ))}
            </ul>
          )}
        </section>
      </div>

      <div className="dashboard-grid">
        <section className="card">
          <div className="card-head">
            <h2><Target size={18} aria-hidden="true" /> Frequently missed concepts</h2>
          </div>
          {data.frequentlyMissed.length === 0 ? (
            <p className="muted">Questions you answer incorrectly in submitted examinations appear here so you know what to revise.</p>
          ) : (
            <ul className="insight-list">
              {data.frequentlyMissed.map((item, i) => (
                <li key={i}>
                  {item.subjectName ? <strong>{item.subjectName}: </strong> : null}
                  “{truncate(item.questionText, 130)}” — missed {pluralize(item.missCount, 'time')}.
                </li>
              ))}
            </ul>
          )}
        </section>

        <section className="card">
          <div className="card-head">
            <h2><ActivityIcon size={18} aria-hidden="true" /> Recent activity</h2>
          </div>
          {data.activities.length === 0 ? (
            <p className="muted">Your recent actions, uploads and attempts will appear here.</p>
          ) : (
            <ul className="activity-list">
              {data.activities.slice(0, 7).map((a) => (
                <li key={a.id}>
                  <span className="activity-dot" aria-hidden="true" />
                  <div>
                    <p>{a.description}</p>
                    <small>{formatRelative(a.createdAt)}</small>
                  </div>
                </li>
              ))}
            </ul>
          )}
        </section>
      </div>

      <section className="quick-links" aria-label="Quick actions">
        <Link to="/subjects?new=1" className="quick-link"><Plus size={18} aria-hidden="true" /><span>New subject</span></Link>
        <Link to="/upload" className="quick-link"><Upload size={18} aria-hidden="true" /><span>Upload notes</span></Link>
        <Link to="/generate" className="quick-link"><Sparkles size={18} aria-hidden="true" /><span>Generate exam</span></Link>
        <Link to="/notes" className="quick-link"><NotebookPen size={18} aria-hidden="true" /><span>Study notes</span></Link>
      </section>
    </div>
  );
}
