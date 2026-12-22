import { afterEach, describe, expect, it, vi } from 'vitest';
import { ApiError, firstFieldErrors } from './errors';
import { HttpApi } from './httpApi';

function mockFetchOnce(status: number, body: unknown, headers: Record<string, string> = { 'Content-Type': 'application/json' }) {
  const response = new Response(body === undefined ? null : JSON.stringify(body), { status, headers });
  const fn = vi.fn().mockResolvedValue(response);
  vi.stubGlobal('fetch', fn);
  return fn;
}

afterEach(() => {
  vi.unstubAllGlobals();
});

describe('HttpApi', () => {
  it('unwraps the data envelope and sends the bearer token', async () => {
    const fetchMock = mockFetchOnce(200, { data: { id: 7, name: 'Biology' } });
    const api = new HttpApi('secret-token');
    const subject = await api.getSubject(7);
    expect(subject.name).toBe('Biology');
    const [url, init] = fetchMock.mock.calls[0];
    expect(url).toBe('/api/subjects/7');
    expect(init.method).toBe('GET');
    expect(init.headers.Authorization).toBe('Bearer secret-token');
  });

  it('builds query strings and omits empty filters', async () => {
    const fetchMock = mockFetchOnce(200, { data: [], meta: { total: 0 } });
    const api = new HttpApi(null);
    await api.listExams({ status: 'draft', search: 'cell', subjectId: undefined });
    expect(fetchMock.mock.calls[0][0]).toBe('/api/exams?status=draft&search=cell&perPage=100');
    expect(fetchMock.mock.calls[0][1].headers.Authorization).toBeUndefined();
  });

  it('maps validation errors to an ApiError with field errors', async () => {
    mockFetchOnce(422, { message: 'Please correct the highlighted fields.', errors: { email: ['An account with this email already exists.'], name: ['Name is required.'] } });
    const api = new HttpApi(null);
    try {
      await api.register({ name: 'A', email: 'amina@example.edu', password: 'secret-pass-1' });
      throw new Error('Expected failure');
    } catch (err) {
      expect(err).toBeInstanceOf(ApiError);
      const apiErr = err as ApiError;
      expect(apiErr.status).toBe(422);
      expect(apiErr.fieldError('email')).toBe('An account with this email already exists.');
      expect(firstFieldErrors(apiErr.errors)).toEqual({ email: 'An account with this email already exists.', name: 'Name is required.' });
    }
  });

  it('keeps AI error codes so the UI can explain failures', async () => {
    mockFetchOnce(503, { message: 'AI features are not configured on the server.', code: 'GEMINI_NOT_CONFIGURED' });
    const api = new HttpApi('token');
    try {
      await api.generateExam({ subjectId: 1, documentIds: [1], questionCount: 5, difficulty: 'medium', types: ['mcq'], durationMinutes: 20 });
      throw new Error('Expected failure');
    } catch (err) {
      const apiErr = err as ApiError;
      expect(apiErr.status).toBe(503);
      expect(apiErr.code).toBe('GEMINI_NOT_CONFIGURED');
      expect(apiErr.network).toBe(false);
    }
  });

  it('flags network failures so the UI can show a clear error', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('Failed to fetch')));
    const api = new HttpApi(null);
    try {
      await api.login({ email: 'a@b.co', password: 'secret-pass-1' });
      throw new Error('Expected failure');
    } catch (err) {
      const apiErr = err as ApiError;
      expect(apiErr.network).toBe(true);
      expect(apiErr.status).toBe(0);
      expect(apiErr.message).toMatch(/Cannot reach the Zimamoto server/);
    }
  });

  it('handles empty 204-style bodies and uploads as multipart form data', async () => {
    const fetchMock = mockFetchOnce(204, undefined, {});
    const api = new HttpApi('token');
    await expect(api.deleteDocument(5)).resolves.toBeUndefined();
    expect(fetchMock.mock.calls[0][0]).toBe('/api/documents/5');
    expect(fetchMock.mock.calls[0][1].method).toBe('DELETE');

    const uploadMock = mockFetchOnce(201, { data: { id: 1, title: 'Notes', status: 'ready' } });
    const file = new File(['photosynthesis notes'], 'notes.txt', { type: 'text/plain' });
    await api.uploadDocument({ subjectId: 3, file, title: 'Week 1' });
    const [url, init] = uploadMock.mock.calls[0];
    expect(url).toBe('/api/documents');
    expect(init.body).toBeInstanceOf(FormData);
    expect(init.headers['Content-Type']).toBeUndefined();
    expect((init.body as FormData).get('subjectId')).toBe('3');
    expect((init.body as FormData).get('title')).toBe('Week 1');
  });

  it('handles a non-JSON error body without leaking parser errors', async () => {
    mockFetchOnce(500, undefined, { 'Content-Type': 'text/html' });
    const api = new HttpApi(null);
    await expect(api.me()).rejects.toMatchObject({ status: 500, message: 'The request failed (HTTP 500).' });
  });
});
