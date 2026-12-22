// Domain types shared by the API client and UI.

export interface User {
  id: number;
  name: string;
  email: string;
  university: string | null;
  programme: string | null;
  yearOfStudy: number | null;
  createdAt: string;
}

export interface RegisterInput {
  name: string;
  email: string;
  password: string;
  university?: string | null;
  programme?: string | null;
  yearOfStudy?: number | null;
}

export interface ProfileInput {
  name: string;
  email: string;
  university: string | null;
  programme: string | null;
  yearOfStudy: number | null;
}

export interface Subject {
  id: number;
  name: string;
  code: string | null;
  description: string | null;
  academicYear: string | null;
  archived: boolean;
  documentCount: number;
  examCount: number;
  publishedExamCount: number;
  attemptCount: number;
  averagePercentage: number | null;
  createdAt: string;
  updatedAt: string;
}

export type SubjectInput = {
  name: string;
  code: string | null;
  description: string | null;
  academicYear: string | null;
};

export interface SubjectDetail extends Subject {
  recentDocuments: StudyDocument[];
  recentExams: Exam[];
  noteCount: number;
}

export type DocumentStatus = 'ready' | 'partial' | 'failed';
export type DocumentSource = 'upload' | 'paste';

export interface StudyDocument {
  id: number;
  subjectId: number;
  subjectName: string | null;
  title: string;
  originalName: string | null;
  mimeType: string | null;
  sizeBytes: number;
  source: DocumentSource;
  status: DocumentStatus;
  errorMessage: string | null;
  charCount: number;
  preview: string;
  extractedText?: string;
  createdAt: string;
  updatedAt: string;
}

export type QuestionType = 'mcq' | 'true_false' | 'short_answer';
export type Difficulty = 'easy' | 'medium' | 'hard' | 'advanced';
export type GradingMode = 'deterministic' | 'ai';

export interface Question {
  id: number;
  examId: number;
  position: number;
  type: QuestionType;
  questionText: string;
  options: string[];
  correctAnswer: string;
  explanation: string;
  difficulty: Difficulty;
  marks: number;
  sourceReference: string | null;
  gradingMode: GradingMode;
}

export interface QuestionInput {
  type: QuestionType;
  questionText: string;
  options: string[];
  difficulty: Difficulty;
  marks: number;
  sourceReference: string | null;
}

export type ExamStatus = 'draft' | 'published';
export type GenerationMode = 'ai' | 'manual';

export interface ExamGenerationSettings {
  questionCount: number;
  types: QuestionType[];
  sourceDocumentIds: number[];
  difficulty: Difficulty;
}

export interface Exam {
  id: number;
  subjectId: number | null;
  subjectName: string | null;
  title: string;
  description: string | null;
  status: ExamStatus;
  difficulty: Difficulty;
  durationMinutes: number;
  generationMode: GenerationMode;
  settings: ExamGenerationSettings | null;
  publishedAt: string | null;
  questionCount: number;
  totalMarks: number;
  attemptCount: number;
  bestPercentage: number | null;
  createdAt: string;
  updatedAt: string;
  questions?: Question[];
}

export interface ExamSettingsInput {
  title: string;
  description?: string | null;
  subjectId: number | null;
  difficulty: Difficulty;
  durationMinutes: number;
}

export interface GenerateExamInput {
  subjectId: number;
  documentIds: number[];
  questionCount: number;
  difficulty: Difficulty;
  types: QuestionType[];
  durationMinutes: number;
  title?: string;
}

export type AttemptStatus = 'in_progress' | 'submitted';

export interface AttemptQuestion {
  id: number;
  position: number;
  type: QuestionType;
  questionText: string;
  options: string[];
  marks: number;
  difficulty: Difficulty;
}

export interface AttemptExamInfo {
  id: number;
  title: string;
  subjectName: string | null;
  durationMinutes: number;
  difficulty: Difficulty;
}

export interface Attempt {
  id: number;
  examId: number;
  examTitle: string | null;
  subjectName: string | null;
  status: AttemptStatus;
  startedAt: string;
  expiresAt: string;
  submittedAt: string | null;
  durationSeconds: number | null;
  totalMarks: number;
  scoreMarks: number | null;
  percentage: number | null;
  correctCount: number;
  incorrectCount: number;
  unansweredCount: number;
  currentIndex: number;
  flagged: number[];
  draftAnswers: Record<string, string>;
  gradingNote: string | null;
  createdAt: string;
  updatedAt: string;
  exam?: AttemptExamInfo | null;
  questions?: AttemptQuestion[] | null;
  remainingSeconds?: number;
}

export interface SaveAnswerResult {
  savedAt: string;
  currentIndex: number;
  flagged: number[];
  draftAnswers: Record<string, string>;
  remainingSeconds: number;
}

export interface ResultAnswer {
  questionId: number;
  position: number;
  type: QuestionType;
  questionText: string;
  options: string[];
  userAnswer: string | null;
  correctAnswer: string;
  isCorrect: boolean | null;
  marksAwarded: number;
  maxMarks: number;
  explanation: string;
  feedback: string | null;
  gradingMode: GradingMode;
  sourceReference: string | null;
  difficulty: Difficulty;
}

export interface ResultExam {
  id: number;
  title: string;
  subjectId: number | null;
  subjectName: string | null;
  durationMinutes: number;
  difficulty: Difficulty;
  status: ExamStatus | null;
  generationMode: GenerationMode;
}

export interface Result {
  attempt: Attempt;
  exam: ResultExam | null;
  answers: ResultAnswer[];
  totalMarks: number;
  scoreMarks: number;
  percentage: number;
  correctCount: number;
  incorrectCount: number;
  unansweredCount: number;
  timeTakenSeconds: number | null;
  gradingNote: string | null;
  feedback: string;
}

export interface StudyNoteSection {
  heading: string;
  content: string;
}

export interface StudyNoteTerm {
  term: string;
  definition: string;
}

export interface StudyNoteExample {
  concept: string;
  example: string;
}

export interface StudyNote {
  id: number;
  subjectId: number;
  subjectName: string | null;
  title: string;
  summary: string;
  sections: StudyNoteSection[];
  keyTerms: StudyNoteTerm[];
  revisionHighlights: string[];
  examples: StudyNoteExample[];
  sourceDocumentIds: number[];
  generationMode: 'ai';
  createdAt: string;
}

export interface Activity {
  id: number;
  type: string;
  description: string;
  createdAt: string;
}

export interface SubjectPerformance {
  subjectId: number;
  subjectName: string;
  attempts: number;
  averagePercentage: number;
}

export interface FrequentlyMissed {
  questionText: string;
  subjectName: string | null;
  missCount: number;
}

export interface Analytics {
  headline: string;
  insights: string[];
  weakSubjects: SubjectPerformance[];
  strongSubjects: SubjectPerformance[];
  priorities: string[];
}

export interface DashboardData {
  counts: {
    subjects: number;
    documents: number;
    exams: number;
    publishedExams: number;
    draftExams: number;
    completedAttempts: number;
    studyNotes: number;
  };
  averagePercentage: number | null;
  recentResults: Attempt[];
  recentExams: Exam[];
  subjectPerformance: SubjectPerformance[];
  frequentlyMissed: FrequentlyMissed[];
  analytics: Analytics;
  activities: Activity[];
}

export interface AiStatus {
  configured: boolean;
  model: string | null;
  envFile?: string;
  envFileFound?: boolean;
}

/** The API surface used by the UI. */
export interface ZimamotoApi {
  register(input: RegisterInput): Promise<{ user: User; token: string }>;
  login(input: { email: string; password: string }): Promise<{ user: User; token: string }>;
  me(): Promise<User>;
  logout(): Promise<void>;
  updateProfile(input: ProfileInput): Promise<User>;
  changePassword(input: { currentPassword: string; password: string; passwordConfirmation: string }): Promise<{ message: string }>;

  listSubjects(params?: { search?: string; archived?: 'active' | 'only' | 'all'; sort?: 'recent' | 'name' }): Promise<Subject[]>;
  getSubject(id: number): Promise<SubjectDetail>;
  createSubject(input: SubjectInput): Promise<Subject>;
  updateSubject(id: number, input: SubjectInput): Promise<Subject>;
  archiveSubject(id: number): Promise<Subject>;
  restoreSubject(id: number): Promise<Subject>;
  deleteSubject(id: number): Promise<void>;

  listDocuments(params?: { subjectId?: number; search?: string; status?: string }): Promise<StudyDocument[]>;
  getDocument(id: number): Promise<StudyDocument>;
  uploadDocument(input: { subjectId: number; title?: string; file: File }): Promise<StudyDocument>;
  pasteDocument(input: { subjectId: number; title: string; content: string }): Promise<StudyDocument>;
  deleteDocument(id: number): Promise<void>;

  aiStatus(): Promise<AiStatus>;
  generateExam(input: GenerateExamInput): Promise<Exam>;
  generateNotes(input: { subjectId: number; documentIds: number[]; title?: string }): Promise<StudyNote>;
  listNotes(params?: { subjectId?: number }): Promise<StudyNote[]>;
  deleteNote(id: number): Promise<void>;

  listExams(params?: { status?: string; subjectId?: number; search?: string }): Promise<Exam[]>;
  getExam(id: number): Promise<Exam>;
  createExam(input: ExamSettingsInput): Promise<Exam>;
  updateExam(id: number, input: ExamSettingsInput): Promise<Exam>;
  deleteExam(id: number, force?: boolean): Promise<void>;
  publishExam(id: number): Promise<Exam>;
  unpublishExam(id: number): Promise<Exam>;
  addQuestion(examId: number, input: QuestionInput): Promise<Question>;
  updateQuestion(examId: number, qid: number, input: QuestionInput): Promise<Question>;
  deleteQuestion(examId: number, qid: number): Promise<Exam>;
  regenerateQuestion(examId: number, qid: number): Promise<Exam>;
  regenerateExam(examId: number): Promise<Exam>;
  listExamAttempts(examId: number): Promise<Attempt[]>;

  startAttempt(examId: number): Promise<Attempt>;
  getAttempt(id: number): Promise<Attempt>;
  saveAnswer(attemptId: number, questionId: number, payload: { answer?: string | null; currentIndex?: number; flagged?: number[] }): Promise<SaveAnswerResult>;
  submitAttempt(attemptId: number, answers?: Record<number, string>): Promise<Result>;
  getResult(attemptId: number): Promise<Result>;

  getDashboard(): Promise<DashboardData>;
}
