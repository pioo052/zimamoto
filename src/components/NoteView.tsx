import { formatDateTime } from '../lib/format';
import type { StudyNote } from '../types';
import { Badge, Modal } from './ui';

/** Read-only study notes viewer. Shared by the notes page and the subject workspace. */
export function NoteViewModal({ note, onClose }: { note: StudyNote | null; onClose: () => void }) {
  return (
    <Modal open={note !== null} title={note?.title ?? 'Study notes'} onClose={onClose} size="lg">
      {note ? (
        <div className="note-view">
          <div className="chip-row">
            <Badge tone="info">Gemini AI</Badge>
            <span className="muted small">{formatDateTime(note.createdAt)}</span>
          </div>
          <h3>Summary</h3>
          <p>{note.summary}</p>
          {note.sections.map((section, i) => (
            <div key={i}>
              <h3>{section.heading}</h3>
              <p className="pre-line">{section.content}</p>
            </div>
          ))}
          {note.keyTerms.length > 0 ? (
            <>
              <h3>Key terms</h3>
              <dl className="term-list">
                {note.keyTerms.map((t, i) => <div key={i}><dt>{t.term}</dt><dd>{t.definition}</dd></div>)}
              </dl>
            </>
          ) : null}
          {note.revisionHighlights.length > 0 ? (
            <>
              <h3>Revision highlights</h3>
              <ul className="insight-list">{note.revisionHighlights.map((h, i) => <li key={i}>{h}</li>)}</ul>
            </>
          ) : null}
          {note.examples.length > 0 ? (
            <>
              <h3>Examples</h3>
              {note.examples.map((ex, i) => <p key={i}><strong>{ex.concept}:</strong> {ex.example}</p>)}
            </>
          ) : null}
        </div>
      ) : null}
    </Modal>
  );
}
