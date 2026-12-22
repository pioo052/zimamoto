import { Badge } from './ui';

export function ExamStatusBadge({ status }: { status: 'draft' | 'published' | string }) {
  return status === 'published' ? <Badge tone="success">Published</Badge> : <Badge tone="warning">Draft</Badge>;
}

export function GenerationBadge({ mode }: { mode: 'ai' | 'manual' | string }) {
  return mode === 'ai' ? <Badge tone="info">Gemini AI</Badge> : <Badge tone="neutral">Manual</Badge>;
}

export function DocumentStatusBadge({ status }: { status: 'ready' | 'partial' | 'failed' | string }) {
  if (status === 'ready') return <Badge tone="success">Ready</Badge>;
  if (status === 'partial') return <Badge tone="warning">Partial text</Badge>;
  return <Badge tone="danger">Unreadable</Badge>;
}

export function AttemptStatusBadge({ status }: { status: 'in_progress' | 'submitted' | string }) {
  return status === 'submitted' ? <Badge tone="success">Submitted</Badge> : <Badge tone="warning">In progress</Badge>;
}
