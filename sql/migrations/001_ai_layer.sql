-- ============================================================================
--  HexMind - AI layer schema
--
--  Everything the model writes, and everything written about the model.
--  Idempotent: safe to run on an existing database (MariaDB 10.2+ / MySQL 8
--  users should drop the IF NOT EXISTS clauses on ALTER).
--
--  Apply with:  mysql -u root hexmind < sql/migrations/001_ai_layer.sql
-- ============================================================================
USE hexmind;

-- ----------------------------------------------------------- CALL LOG ------
-- One row per attempt, including retries, rejections and fallbacks. This is
-- the evidence trail: every AI decision in HexMind can be traced back to a row
-- here with its task, prompt version, model, latency, confidence and outcome.
CREATE TABLE IF NOT EXISTS ai_calls (
  id                BIGINT AUTO_INCREMENT PRIMARY KEY,
  task              VARCHAR(60)  NOT NULL,
  prompt_version    VARCHAR(12)  NOT NULL DEFAULT 'v1',
  model             VARCHAR(140) NOT NULL,
  user_id           INT DEFAULT NULL,
  context           VARCHAR(80)  DEFAULT NULL,
  status            ENUM('ok','ok_retry','invalid','error','fallback','cache_hit','disabled') NOT NULL,
  attempt           TINYINT NOT NULL DEFAULT 1,
  latency_ms        INT NOT NULL DEFAULT 0,
  max_tokens        INT NOT NULL DEFAULT 0,
  prompt_tokens     INT NOT NULL DEFAULT 0,
  completion_tokens INT NOT NULL DEFAULT 0,
  cost_usd          DECIMAL(10,6) NOT NULL DEFAULT 0.000000,
  confidence        DECIMAL(4,3) DEFAULT NULL,
  error             VARCHAR(500) DEFAULT NULL,
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_aicall_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_aicall_task (task, created_at),
  INDEX idx_aicall_status (status, created_at),
  INDEX idx_aicall_created (created_at)
) ENGINE=InnoDB;

ALTER TABLE ai_calls ADD COLUMN IF NOT EXISTS max_tokens INT NOT NULL DEFAULT 0 AFTER latency_ms;
ALTER TABLE ai_calls ADD COLUMN IF NOT EXISTS confidence DECIMAL(4,3) DEFAULT NULL AFTER cost_usd;

-- -------------------------------------------------------------- CACHE ------
-- Identical requests are never paid for twice. Keyed on task + prompt version
-- + model + rendered prompt, so bumping a prompt version invalidates naturally.
CREATE TABLE IF NOT EXISTS ai_cache (
  cache_key   CHAR(64) PRIMARY KEY,
  task        VARCHAR(60) NOT NULL,
  payload     MEDIUMTEXT NOT NULL,
  hits        INT NOT NULL DEFAULT 0,
  last_hit_at DATETIME DEFAULT NULL,
  expires_at  DATETIME NOT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_aicache_task (task),
  INDEX idx_aicache_expiry (expires_at)
) ENGINE=InnoDB;

-- --------------------------------------------------------- JOB QUEUE -------
-- The self-running layer. Long work is queued, retried with backoff, and
-- deduplicated so a stuck job cannot be enqueued a thousand times.
CREATE TABLE IF NOT EXISTS ai_jobs (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  job_type    VARCHAR(50) NOT NULL,
  payload     TEXT DEFAULT NULL,
  dedupe_key  VARCHAR(120) DEFAULT NULL,
  priority    TINYINT NOT NULL DEFAULT 5,
  status      ENUM('queued','running','done','failed') NOT NULL DEFAULT 'queued',
  attempts    TINYINT NOT NULL DEFAULT 0,
  run_after   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  started_at  DATETIME DEFAULT NULL,
  finished_at DATETIME DEFAULT NULL,
  result      VARCHAR(500) DEFAULT NULL,
  error       VARCHAR(500) DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_job_dedupe (dedupe_key),
  INDEX idx_job_queue (status, run_after, priority)
) ENGINE=InnoDB;

-- ---------------------------------------------------------- SETTINGS -------
-- Thresholds and tuning knobs. `source` records who last moved each one: the
-- shipped default, the model's own tuning pass, or an administrator override.
CREATE TABLE IF NOT EXISTS ai_settings (
  setting_key   VARCHAR(60) PRIMARY KEY,
  setting_value VARCHAR(255) NOT NULL,
  source        ENUM('admin','model','default') NOT NULL DEFAULT 'default',
  reason        VARCHAR(500) DEFAULT NULL,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

INSERT IGNORE INTO ai_settings (setting_key, setting_value, source, reason) VALUES
  ('weak_threshold',     '50', 'default', 'Shipped default'),
  ('strong_threshold',   '75', 'default', 'Shipped default'),
  ('bank_min_unused',     '6', 'default', 'Shipped default'),
  ('content_stale_days', '45', 'default', 'Shipped default');

-- ------------------------------------------------- GENERATED CONTENT -------
-- Remedial writing, cached per topic and variant (reading level / language).
CREATE TABLE IF NOT EXISTS generated_content (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  topic_id       INT NOT NULL,
  variant        VARCHAR(40) NOT NULL DEFAULT 'default',
  payload        MEDIUMTEXT NOT NULL,
  model          VARCHAR(140) DEFAULT NULL,
  prompt_version VARCHAR(12)  DEFAULT NULL,
  read_minutes   INT NOT NULL DEFAULT 8,
  is_stale       TINYINT(1) NOT NULL DEFAULT 0,
  views          INT NOT NULL DEFAULT 0,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_content (topic_id, variant),
  CONSTRAINT fk_content_topic FOREIGN KEY (topic_id) REFERENCES topics(id) ON DELETE CASCADE,
  INDEX idx_content_stale (is_stale, updated_at)
) ENGINE=InnoDB;

-- --------------------------------------------------- MISCONCEPTIONS --------
-- The point of the whole platform: not that a student is weak, but what they
-- believe that is wrong, and whether it is still open.
CREATE TABLE IF NOT EXISTS misconceptions (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  user_id     INT NOT NULL,
  topic_id    INT NOT NULL,
  label       VARCHAR(300) NOT NULL,
  detail      TEXT DEFAULT NULL,
  answer_id   INT DEFAULT NULL,
  confidence  DECIMAL(4,3) NOT NULL DEFAULT 0.500,
  times_seen  INT NOT NULL DEFAULT 1,
  status      ENUM('open','resolved') NOT NULL DEFAULT 'open',
  first_seen  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  resolved_at DATETIME DEFAULT NULL,
  CONSTRAINT fk_misc_user  FOREIGN KEY (user_id)  REFERENCES users(id)  ON DELETE CASCADE,
  CONSTRAINT fk_misc_topic FOREIGN KEY (topic_id) REFERENCES topics(id) ON DELETE CASCADE,
  INDEX idx_misc_user (user_id, status),
  INDEX idx_misc_topic (topic_id, status)
) ENGINE=InnoDB;

-- ------------------------------------------------ ADAPTIVE SESSIONS --------
-- One per adaptive attempt: which questions were served, and the model's
-- reason for each choice and for stopping.
CREATE TABLE IF NOT EXISTS adaptive_sessions (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  attempt_id  INT NOT NULL,
  user_id     INT NOT NULL,
  subject_id  INT NOT NULL,
  asked       TEXT DEFAULT NULL,
  decisions   MEDIUMTEXT DEFAULT NULL,
  status      ENUM('running','complete','abandoned') NOT NULL DEFAULT 'running',
  stop_reason VARCHAR(400) DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_adaptive_attempt (attempt_id),
  CONSTRAINT fk_adapt_attempt FOREIGN KEY (attempt_id) REFERENCES quiz_attempts(id) ON DELETE CASCADE,
  CONSTRAINT fk_adapt_user    FOREIGN KEY (user_id)    REFERENCES users(id)         ON DELETE CASCADE,
  CONSTRAINT fk_adapt_subject FOREIGN KEY (subject_id) REFERENCES subjects(id)      ON DELETE CASCADE,
  INDEX idx_adapt_user (user_id, status)
) ENGINE=InnoDB;

-- ---------------------------------------------------------- REPORTS --------
CREATE TABLE IF NOT EXISTS ai_reports (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  scope      ENUM('class','subject','student') NOT NULL DEFAULT 'class',
  subject_id INT DEFAULT NULL,
  year_level TINYINT DEFAULT NULL,
  student_id INT DEFAULT NULL,
  teacher_id INT DEFAULT NULL,
  period     VARCHAR(40) NOT NULL,
  headline   VARCHAR(250) DEFAULT NULL,
  body       MEDIUMTEXT NOT NULL,
  meta       TEXT DEFAULT NULL,
  cohort     INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_report_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
  CONSTRAINT fk_report_student FOREIGN KEY (student_id) REFERENCES users(id)    ON DELETE CASCADE,
  CONSTRAINT fk_report_teacher FOREIGN KEY (teacher_id) REFERENCES users(id)    ON DELETE SET NULL,
  INDEX idx_report_scope (scope, created_at),
  INDEX idx_report_subject (subject_id, period)
) ENGINE=InnoDB;

-- ------------------------------------------------- RESOURCE MATCHES --------
CREATE TABLE IF NOT EXISTS resource_matches (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  topic_id    INT NOT NULL,
  resource_id INT NOT NULL,
  score       INT NOT NULL DEFAULT 0,
  reason      VARCHAR(300) DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_match (topic_id, resource_id),
  CONSTRAINT fk_match_topic FOREIGN KEY (topic_id)    REFERENCES topics(id)    ON DELETE CASCADE,
  CONSTRAINT fk_match_res   FOREIGN KEY (resource_id) REFERENCES resources(id) ON DELETE CASCADE,
  INDEX idx_match_topic (topic_id, score)
) ENGINE=InnoDB;

-- ------------------------------- PROVENANCE ON EXISTING TABLES -------------
-- Generated questions carry where they came from and whether the judge model
-- cleared them. is_approved = 0 means quarantined: never served to a student.
ALTER TABLE questions
  ADD COLUMN IF NOT EXISTS misconception VARCHAR(300) DEFAULT NULL AFTER explanation,
  ADD COLUMN IF NOT EXISTS bank_hash     CHAR(40)     DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS times_served  INT NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS is_approved   TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS approved_by   INT DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS model         VARCHAR(140) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP;

-- Free-text answers and the model's marking of them.
ALTER TABLE attempt_answers
  ADD COLUMN IF NOT EXISTS answer_text      TEXT DEFAULT NULL AFTER selected_option,
  ADD COLUMN IF NOT EXISTS ai_score         DECIMAL(4,3) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS ai_confidence    DECIMAL(4,3) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS ai_misconception VARCHAR(300) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS ai_feedback      VARCHAR(400) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS guessed          TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS answered_at      DATETIME DEFAULT NULL;

-- Mastery: the model's score and its written justification live beside the
-- measured signals, never overwriting them.
ALTER TABLE topic_performance
  ADD COLUMN IF NOT EXISTS ai_mastery       DECIMAL(5,2) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS ai_verdict       ENUM('WEAK','MODERATE','STRONG') DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS ai_confidence    DECIMAL(4,3) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS ai_justification VARCHAR(400) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS ai_next_step     VARCHAR(300) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS ai_scored_at     DATETIME DEFAULT NULL;

ALTER TABLE learning_paths
  ADD COLUMN IF NOT EXISTS generated_by   ENUM('ai','fallback') NOT NULL DEFAULT 'fallback' AFTER summary,
  ADD COLUMN IF NOT EXISTS model          VARCHAR(140) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS prompt_version VARCHAR(12)  DEFAULT NULL;

ALTER TABLE learning_path_items
  ADD COLUMN IF NOT EXISTS title   VARCHAR(200) DEFAULT NULL AFTER action_type,
  ADD COLUMN IF NOT EXISTS minutes INT NOT NULL DEFAULT 25 AFTER reason;

ALTER TABLE quizzes     ADD COLUMN IF NOT EXISTS is_adaptive TINYINT(1) NOT NULL DEFAULT 0 AFTER is_diagnostic;
ALTER TABLE chat_messages ADD COLUMN IF NOT EXISTS model VARCHAR(140) DEFAULT NULL;
ALTER TABLE reminders
  ADD COLUMN IF NOT EXISTS title      VARCHAR(160) DEFAULT NULL AFTER topic_id,
  ADD COLUMN IF NOT EXISTS written_by ENUM('ai','system') NOT NULL DEFAULT 'system';
