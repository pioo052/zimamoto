-- Zimamoto schema (MySQL 5.7+ / MariaDB 10.2+). Safe to run on every boot.

CREATE TABLE IF NOT EXISTS users (
  id INT NOT NULL AUTO_INCREMENT,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL COLLATE utf8mb4_unicode_ci,
  password_hash VARCHAR(255) NOT NULL,
  university VARCHAR(160) NULL,
  programme VARCHAR(160) NULL,
  year_of_study INT NULL,
  created_at VARCHAR(19) NOT NULL,
  updated_at VARCHAR(19) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY users_email_unique (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auth_tokens (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  token_hash CHAR(64) NOT NULL,
  expires_at VARCHAR(19) NOT NULL,
  created_at VARCHAR(19) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY auth_tokens_token_hash_unique (token_hash),
  KEY auth_tokens_user_idx (user_id),
  CONSTRAINT fk_auth_tokens_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subjects (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  name VARCHAR(120) NOT NULL,
  code VARCHAR(30) NULL,
  description VARCHAR(2000) NULL,
  academic_year VARCHAR(30) NULL,
  archived_at VARCHAR(19) NULL,
  created_at VARCHAR(19) NOT NULL,
  updated_at VARCHAR(19) NOT NULL,
  active_name VARCHAR(120) GENERATED ALWAYS AS (IF(archived_at IS NULL, name, NULL)) STORED,
  PRIMARY KEY (id),
  UNIQUE KEY subjects_active_unique (user_id, active_name),
  KEY subjects_user_idx (user_id, archived_at),
  CONSTRAINT fk_subjects_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS documents (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  subject_id INT NOT NULL,
  title VARCHAR(140) NOT NULL,
  original_name VARCHAR(255) NULL,
  mime_type VARCHAR(120) NULL,
  size_bytes BIGINT NOT NULL DEFAULT 0,
  storage_path VARCHAR(255) NULL,
  source VARCHAR(10) NOT NULL DEFAULT 'upload',
  status VARCHAR(10) NOT NULL DEFAULT 'ready',
  error_message TEXT NULL,
  extracted_text MEDIUMTEXT NOT NULL,
  char_count INT NOT NULL DEFAULT 0,
  created_at VARCHAR(19) NOT NULL,
  updated_at VARCHAR(19) NOT NULL,
  PRIMARY KEY (id),
  KEY documents_user_idx (user_id, subject_id),
  CONSTRAINT fk_documents_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_documents_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
  CONSTRAINT documents_source_check CHECK (source IN ('upload', 'paste')),
  CONSTRAINT documents_status_check CHECK (status IN ('ready', 'partial', 'failed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS exams (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  subject_id INT NULL,
  title VARCHAR(160) NOT NULL,
  description VARCHAR(1000) NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'draft',
  difficulty VARCHAR(10) NOT NULL DEFAULT 'medium',
  duration_minutes INT NOT NULL DEFAULT 30,
  generation_mode VARCHAR(10) NOT NULL DEFAULT 'ai',
  settings_json TEXT NULL,
  published_at VARCHAR(19) NULL,
  created_at VARCHAR(19) NOT NULL,
  updated_at VARCHAR(19) NOT NULL,
  PRIMARY KEY (id),
  KEY exams_user_idx (user_id, status),
  CONSTRAINT fk_exams_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_exams_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE SET NULL,
  CONSTRAINT exams_status_check CHECK (status IN ('draft', 'published')),
  CONSTRAINT exams_difficulty_check CHECK (difficulty IN ('easy', 'medium', 'hard', 'advanced')),
  CONSTRAINT exams_generation_mode_check CHECK (generation_mode IN ('ai', 'manual'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS exam_questions (
  id INT NOT NULL AUTO_INCREMENT,
  exam_id INT NOT NULL,
  position INT NOT NULL DEFAULT 1,
  type VARCHAR(20) NOT NULL,
  question_text TEXT NOT NULL,
  options_json TEXT NOT NULL,
  correct_answer TEXT NOT NULL,
  explanation TEXT NOT NULL,
  difficulty VARCHAR(10) NOT NULL DEFAULT 'medium',
  marks INT NOT NULL DEFAULT 1,
  source_reference VARCHAR(200) NULL,
  grading_mode VARCHAR(15) NOT NULL DEFAULT 'deterministic',
  created_at VARCHAR(19) NOT NULL,
  updated_at VARCHAR(19) NOT NULL,
  PRIMARY KEY (id),
  KEY exam_questions_exam_idx (exam_id, position),
  CONSTRAINT fk_exam_questions_exam FOREIGN KEY (exam_id) REFERENCES exams(id) ON DELETE CASCADE,
  CONSTRAINT exam_questions_type_check CHECK (type IN ('mcq', 'true_false', 'short_answer')),
  CONSTRAINT exam_questions_difficulty_check CHECK (difficulty IN ('easy', 'medium', 'hard', 'advanced')),
  CONSTRAINT exam_questions_marks_check CHECK (marks >= 1),
  CONSTRAINT exam_questions_grading_mode_check CHECK (grading_mode IN ('deterministic', 'ai'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS exam_attempts (
  id INT NOT NULL AUTO_INCREMENT,
  exam_id INT NOT NULL,
  user_id INT NOT NULL,
  status VARCHAR(15) NOT NULL DEFAULT 'in_progress',
  started_at VARCHAR(19) NOT NULL,
  expires_at VARCHAR(19) NOT NULL,
  submitted_at VARCHAR(19) NULL,
  duration_seconds INT NULL,
  total_marks INT NOT NULL DEFAULT 0,
  score_marks DOUBLE NULL,
  percentage DOUBLE NULL,
  correct_count INT NOT NULL DEFAULT 0,
  incorrect_count INT NOT NULL DEFAULT 0,
  unanswered_count INT NOT NULL DEFAULT 0,
  current_index INT NOT NULL DEFAULT 0,
  flagged_json TEXT NOT NULL,
  draft_answers_json MEDIUMTEXT NOT NULL,
  grading_note TEXT NULL,
  created_at VARCHAR(19) NOT NULL,
  updated_at VARCHAR(19) NOT NULL,
  active_key VARCHAR(32) GENERATED ALWAYS AS (IF(status = 'in_progress', CONCAT(exam_id, ':', user_id), NULL)) STORED,
  PRIMARY KEY (id),
  UNIQUE KEY attempts_one_active (active_key),
  KEY attempts_user_idx (user_id, status),
  CONSTRAINT fk_exam_attempts_exam FOREIGN KEY (exam_id) REFERENCES exams(id) ON DELETE CASCADE,
  CONSTRAINT fk_exam_attempts_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT exam_attempts_status_check CHECK (status IN ('in_progress', 'submitted'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS attempt_answers (
  id INT NOT NULL AUTO_INCREMENT,
  attempt_id INT NOT NULL,
  question_id INT NOT NULL,
  user_answer TEXT NULL,
  is_correct TINYINT NULL,
  marks_awarded DOUBLE NOT NULL DEFAULT 0,
  max_marks INT NOT NULL DEFAULT 0,
  grading_mode VARCHAR(15) NOT NULL DEFAULT 'deterministic',
  correct_answer TEXT NOT NULL,
  explanation TEXT NOT NULL,
  feedback TEXT NULL,
  answered_at VARCHAR(19) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY attempt_answers_attempt_question_unique (attempt_id, question_id),
  KEY attempt_answers_attempt_idx (attempt_id),
  CONSTRAINT fk_attempt_answers_attempt FOREIGN KEY (attempt_id) REFERENCES exam_attempts(id) ON DELETE CASCADE,
  CONSTRAINT fk_attempt_answers_question FOREIGN KEY (question_id) REFERENCES exam_questions(id) ON DELETE CASCADE,
  CONSTRAINT attempt_answers_grading_mode_check CHECK (grading_mode IN ('deterministic', 'ai'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS study_notes (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  subject_id INT NOT NULL,
  title VARCHAR(160) NOT NULL,
  content_json MEDIUMTEXT NOT NULL,
  source_document_ids_json TEXT NOT NULL,
  generation_mode VARCHAR(10) NOT NULL DEFAULT 'ai',
  created_at VARCHAR(19) NOT NULL,
  PRIMARY KEY (id),
  KEY study_notes_user_idx (user_id, subject_id),
  CONSTRAINT fk_study_notes_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_study_notes_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
  CONSTRAINT study_notes_generation_mode_check CHECK (generation_mode IN ('ai'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS activities (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  type VARCHAR(50) NOT NULL,
  description TEXT NOT NULL,
  subject_id INT NULL,
  exam_id INT NULL,
  created_at VARCHAR(19) NOT NULL,
  PRIMARY KEY (id),
  KEY activities_user_idx (user_id, created_at),
  CONSTRAINT fk_activities_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_activities_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE SET NULL,
  CONSTRAINT fk_activities_exam FOREIGN KEY (exam_id) REFERENCES exams(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_generations (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  type VARCHAR(50) NOT NULL,
  model VARCHAR(100) NULL,
  status VARCHAR(10) NOT NULL,
  error_message TEXT NULL,
  duration_ms INT NULL,
  created_at VARCHAR(19) NOT NULL,
  PRIMARY KEY (id),
  KEY ai_generations_user_idx (user_id, created_at),
  CONSTRAINT fk_ai_generations_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT ai_generations_status_check CHECK (status IN ('success', 'error'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_limits (
  bucket VARCHAR(20) NOT NULL,
  rate_key VARCHAR(128) NOT NULL,
  window_start BIGINT NOT NULL,
  count INT NOT NULL,
  PRIMARY KEY (bucket, rate_key),
  KEY rate_limits_window_idx (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
