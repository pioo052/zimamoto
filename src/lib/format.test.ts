import { describe, expect, it } from 'vitest';
import { formatClock, formatDurationLong, formatPercent, initials, parseUtc, pluralize, toSqlUtc, truncate } from './format';

describe('format helpers', () => {
  it('parses backend UTC timestamps and round-trips them', () => {
    const date = parseUtc('2026-03-05 14:30:05');
    expect(date?.toISOString()).toBe('2026-03-05T14:30:05.000Z');
    expect(toSqlUtc(date as Date)).toBe('2026-03-05 14:30:05');
    expect(parseUtc(null)).toBeNull();
    expect(parseUtc('not a date')).toBeNull();
  });

  it('formats a countdown clock', () => {
    expect(formatClock(0)).toBe('00:00');
    expect(formatClock(65)).toBe('01:05');
    expect(formatClock(3661)).toBe('1:01:01');
    expect(formatClock(-5)).toBe('00:00');
  });

  it('formats percentages without trailing zeros', () => {
    expect(formatPercent(null)).toBe('—');
    expect(formatPercent(50)).toBe('50%');
    expect(formatPercent(66.666)).toBe('66.7%');
  });

  it('formats durations, initials, plural words and truncation', () => {
    expect(formatDurationLong(45)).toBe('45 sec');
    expect(formatDurationLong(600)).toBe('10 min');
    expect(formatDurationLong(125)).toBe('2 min 5 sec');
    expect(formatDurationLong(null)).toBe('—');
    expect(initials('Amina Juma')).toBe('AJ');
    expect(initials('')).toBe('?');
    expect(pluralize(1, 'question')).toBe('1 question');
    expect(pluralize(3, 'question')).toBe('3 questions');
    expect(truncate('abcdefghij', 5)).toBe('abcd…');
  });
});
