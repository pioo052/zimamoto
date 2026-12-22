import type {
  AiStatus, Attempt, DashboardData, Exam, ExamSettingsInput, GenerateExamInput, ProfileInput, Question, QuestionInput,
  RegisterInput, Result, SaveAnswerResult, StudyDocument, StudyNote, Subject, SubjectDetail, SubjectInput, User, ZimamotoApi,
} from '../types';
import { ApiError } from './errors';

type Query = Record<string, string | number | undefined | null>;

function withQuery(path: string, params?: Query): string {
  if (!params) return path;
  const search = new URLSearchParams();
  for (const [key, value] of Object.entries(params)) {
    if (value !== undefined && value !== null && value !== '') search.set(key, String(value));
  }
  const qs = search.toString();
  return qs ? `${path}?${qs}` : path;
}

function normalizeErrors(input: unknown): Record<string, string[]> {
  if (!input || typeof input !== 'object') return {};
  const result: Record<string, string[]> = {};
  for (const [key, value] of Object.entries(input as Record<string, unknown>)) {
    if (Array.isArray(value)) result[key] = value.map(String);
    else if (typeof value === 'string') result[key] = [value];
  }
  return result;
}

/** Talks to the plain-PHP Zimamoto backend at /api. */
export class HttpApi implements ZimamotoApi {
  private token: string | null;

  constructor(token: string | null) {
    this.token = token;
  }

  private async request<T>(method: string, path: string, body?: unknown, form?: FormData): Promise<T> {
    const headers: Record<string, string> = { Accept: 'application/json' };
    if (this.token) headers.Authorization = `Bearer ${this.token}`;
    let payload: BodyInit | undefined;
    if (form) {
      payload = form;
    } else if (body !== undefined) {
      headers['Content-Type'] = 'application/json';
      payload = JSON.stringify(body);
    }
    let res: Response;
    try {
      res = await fetch(`/api${path}`, { method, headers, body: payload });
    } catch {
      throw new ApiError(0, 'Cannot reach the Zimamoto server. Check that the backend is running and try again.', {}, 'NETWORK_ERROR', true);
    }
    const text = await res.text();
    let json: unknown = null;
    if (text) {
      try {
        json = JSON.parse(text);
      } catch {
        json = null;
      }
    }
    if (!res.ok) {
      const obj = json && typeof json === 'object' ? (json as Record<string, unknown>) : {};
      const message = typeof obj.message === 'string' && obj.message ? obj.message : `The request failed (HTTP ${res.status}).`;
      throw new ApiError(res.status, message, normalizeErrors(obj.errors), typeof obj.code === 'string' ? obj.code : null);
    }
    if (json === null) return undefined as T;
    return (json as { data: T }).data;
  }

  register(input: RegisterInput) {
    return this.request<{ user: User; token: string }>('POST', '/auth/register', input);
  }
  login(input: { email: string; password: string }) {
    return this.request<{ user: User; token: string }>('POST', '/auth/login', input);
  }
  me() {
    return this.request<User>('GET', '/auth/me');
  }
  async logout() {
    await this.request<{ message: string }>('POST', '/auth/logout');
  }
  updateProfile(input: ProfileInput) {
    return this.request<User>('PUT', '/profile', input);
  }
  changePassword(input: { currentPassword: string; password: string; passwordConfirmation: string }) {
    return this.request<{ message: string }>('POST', '/profile/password', input);
  }

  listSubjects(params?: { search?: string; archived?: 'active' | 'only' | 'all'; sort?: 'recent' | 'name' }) {
    return this.request<Subject[]>('GET', withQuery('/subjects', { search: params?.search, archived: params?.archived, sort: params?.sort, perPage: 100 }));
  }
  getSubject(id: number) {
    return this.request<SubjectDetail>('GET', `/subjects/${id}`);
  }
  createSubject(input: SubjectInput) {
    return this.request<Subject>('POST', '/subjects', input);
  }
  updateSubject(id: number, input: SubjectInput) {
    return this.request<Subject>('PUT', `/subjects/${id}`, input);
  }
  archiveSubject(id: number) {
    return this.request<Subject>('POST', `/subjects/${id}/archive`);
  }
  restoreSubject(id: number) {
    return this.request<Subject>('POST', `/subjects/${id}/restore`);
  }
  async deleteSubject(id: number) {
    await this.request<{ message: string }>('DELETE', `/subjects/${id}`);
  }

  listDocuments(params?: { subjectId?: number; search?: string; status?: string }) {
    return this.request<StudyDocument[]>('GET', withQuery('/documents', { subjectId: params?.subjectId, search: params?.search, status: params?.status, perPage: 100 }));
  }
  getDocument(id: number) {
    return this.request<StudyDocument>('GET', `/documents/${id}`);
  }
  uploadDocument(input: { subjectId: number; title?: string; file: File }) {
    const form = new FormData();
    form.append('subjectId', String(input.subjectId));
    if (input.title && input.title.trim()) form.append('title', input.title.trim());
    form.append('file', input.file, input.file.name);
    return this.request<StudyDocument>('POST', '/documents', undefined, form);
  }
  pasteDocument(input: { subjectId: number; title: string; content: string }) {
    return this.request<StudyDocument>('POST', '/documents', input);
  }
  async deleteDocument(id: number) {
    await this.request<{ message: string }>('DELETE', `/documents/${id}`);
  }

  aiStatus() {
    return this.request<AiStatus>('GET', '/ai/status');
  }
  generateExam(input: GenerateExamInput) {
    return this.request<Exam>('POST', '/ai/exams', input);
  }
  generateNotes(input: { subjectId: number; documentIds: number[]; title?: string }) {
    return this.request<StudyNote>('POST', '/ai/study-notes', input);
  }
  listNotes(params?: { subjectId?: number }) {
    return this.request<StudyNote[]>('GET', withQuery('/study-notes', { subjectId: params?.subjectId, perPage: 50 }));
  }
  async deleteNote(id: number) {
    await this.request<{ message: string }>('DELETE', `/study-notes/${id}`);
  }

  listExams(params?: { status?: string; subjectId?: number; search?: string }) {
    return this.request<Exam[]>('GET', withQuery('/exams', { status: params?.status, subjectId: params?.subjectId, search: params?.search, perPage: 100 }));
  }
  getExam(id: number) {
    return this.request<Exam>('GET', `/exams/${id}`);
  }
  createExam(input: ExamSettingsInput) {
    return this.request<Exam>('POST', '/exams', input);
  }
  updateExam(id: number, input: ExamSettingsInput) {
    return this.request<Exam>('PUT', `/exams/${id}`, input);
  }
  async deleteExam(id: number, force = false) {
    await this.request<{ message: string }>('DELETE', force ? `/exams/${id}/force` : `/exams/${id}`);
  }
  publishExam(id: number) {
    return this.request<Exam>('POST', `/exams/${id}/publish`);
  }
  unpublishExam(id: number) {
    return this.request<Exam>('POST', `/exams/${id}/unpublish`);
  }
  addQuestion(examId: number, input: QuestionInput) {
    return this.request<Question>('POST', `/exams/${examId}/questions`, input);
  }
  updateQuestion(examId: number, qid: number, input: QuestionInput) {
    return this.request<Question>('PUT', `/exams/${examId}/questions/${qid}`, input);
  }
  deleteQuestion(examId: number, qid: number) {
    return this.request<Exam>('DELETE', `/exams/${examId}/questions/${qid}`);
  }
  regenerateQuestion(examId: number, qid: number) {
    return this.request<Exam>('POST', `/exams/${examId}/questions/${qid}/regenerate`);
  }
  regenerateExam(examId: number) {
    return this.request<Exam>('POST', `/exams/${examId}/regenerate`);
  }
  listExamAttempts(examId: number) {
    return this.request<Attempt[]>('GET', withQuery(`/exams/${examId}/attempts`, { perPage: 50 }));
  }

  startAttempt(examId: number) {
    return this.request<Attempt>('POST', `/exams/${examId}/attempts`);
  }
  getAttempt(id: number) {
    return this.request<Attempt>('GET', `/attempts/${id}`);
  }
  saveAnswer(attemptId: number, questionId: number, payload: { answer?: string | null; currentIndex?: number; flagged?: number[] }) {
    return this.request<SaveAnswerResult>('PUT', `/attempts/${attemptId}/answers/${questionId}`, payload);
  }
  submitAttempt(attemptId: number, answers?: Record<number, string>) {
    return this.request<Result>('POST', `/attempts/${attemptId}/submit`, answers ? { answers } : {});
  }
  getResult(attemptId: number) {
    return this.request<Result>('GET', `/attempts/${attemptId}/result`);
  }

  getDashboard() {
    return this.request<DashboardData>('GET', '/dashboard');
  }
}
