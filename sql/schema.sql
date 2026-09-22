-- ============================================================================
--  HexMind - AI-based Smart Adaptive Learning Platform
--  Database schema (MySQL / MariaDB)
--  Mirrors the DATABASE tier of the system architecture:
--  Users | Courses | Quizzes & Questions | Results & Progress | Resources | Logs
-- ============================================================================

CREATE DATABASE IF NOT EXISTS hexmind CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE hexmind;

-- ---------------------------------------------------------------- USERS ----
CREATE TABLE users (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(120)  NOT NULL,
  email         VARCHAR(160)  NOT NULL UNIQUE,
  password_hash VARCHAR(255)  NOT NULL,
  role          ENUM('student','teacher','admin') NOT NULL DEFAULT 'student',
  roll_no       VARCHAR(40)   DEFAULT NULL,
  year_level    TINYINT       DEFAULT NULL,   -- 1, 2 or 3 for students; NULL for staff
  department    VARCHAR(120)  DEFAULT NULL,
  avatar_seed   VARCHAR(20)   DEFAULT NULL,
  is_active     TINYINT(1)    NOT NULL DEFAULT 1,
  last_login    DATETIME      DEFAULT NULL,
  created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_users_role (role),
  INDEX idx_users_year (role, year_level)
) ENGINE=InnoDB;

-- -------------------------------------------------------------- COURSES ----
CREATE TABLE subjects (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  code        VARCHAR(30)  NOT NULL UNIQUE,
  name        VARCHAR(160) NOT NULL,
  description TEXT,
  semester    TINYINT      NOT NULL DEFAULT 1,  -- 1..6
  year_level  TINYINT      NOT NULL DEFAULT 1,  -- CEIL(semester/2): 1-2 => yr1, 3-4 => yr2, 5-6 => yr3
  department  VARCHAR(120) DEFAULT NULL,
  created_by  INT DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_subject_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_subject_year (year_level, semester)
) ENGINE=InnoDB;

-- A syllabus is uploaded once per subject and split into units; topics hang
-- off units. Existing topics may have no unit, so the link is nullable.
CREATE TABLE units (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  subject_id  INT NOT NULL,
  unit_no     INT NOT NULL,
  title       VARCHAR(200) NOT NULL,
  description TEXT,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_unit_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
  UNIQUE KEY uq_unit (subject_id, unit_no),
  INDEX idx_unit_subject (subject_id, unit_no)
) ENGINE=InnoDB;

-- One row per syllabus upload, kept so a faculty member can see what an import
-- actually produced and roll their expectations accordingly.
CREATE TABLE syllabus_imports (
  id               INT AUTO_INCREMENT PRIMARY KEY,
  subject_id       INT NOT NULL,
  uploaded_by      INT DEFAULT NULL,
  source_name      VARCHAR(200) DEFAULT NULL,
  raw_text         MEDIUMTEXT,
  units_created    INT NOT NULL DEFAULT 0,
  topics_created   INT NOT NULL DEFAULT 0,
  questions_created INT NOT NULL DEFAULT 0,
  generator        ENUM('ai','template') NOT NULL DEFAULT 'template',
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_import_subject FOREIGN KEY (subject_id)  REFERENCES subjects(id) ON DELETE CASCADE,
  CONSTRAINT fk_import_user    FOREIGN KEY (uploaded_by) REFERENCES users(id)    ON DELETE SET NULL
) ENGINE=InnoDB;

-- Topics are the unit the whole platform personalises on.
CREATE TABLE topics (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  subject_id  INT NOT NULL,
  unit_id     INT DEFAULT NULL,                -- syllabus unit this topic belongs to
  name        VARCHAR(160) NOT NULL,
  description TEXT,
  sequence    INT NOT NULL DEFAULT 1,          -- teaching order / prerequisite chain
  difficulty  ENUM('easy','medium','hard') NOT NULL DEFAULT 'medium',
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_topic_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
  CONSTRAINT fk_topic_unit    FOREIGN KEY (unit_id)    REFERENCES units(id)    ON DELETE SET NULL,
  INDEX idx_topic_subject (subject_id, sequence)
) ENGINE=InnoDB;

-- Which students are enrolled in which subject (and who teaches it).
CREATE TABLE enrollments (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  user_id     INT NOT NULL,
  subject_id  INT NOT NULL,
  role_in     ENUM('student','teacher') NOT NULL DEFAULT 'student',
  enrolled_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_enroll (user_id, subject_id, role_in),
  CONSTRAINT fk_enroll_user    FOREIGN KEY (user_id)    REFERENCES users(id)    ON DELETE CASCADE,
  CONSTRAINT fk_enroll_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- -------------------------------------------- QUIZZES & QUESTIONS ----------
CREATE TABLE quizzes (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  subject_id      INT NOT NULL,
  topic_id        INT DEFAULT NULL,             -- NULL = mixed diagnostic across subject
  title           VARCHAR(200) NOT NULL,
  description     TEXT,
  difficulty      ENUM('easy','medium','hard') NOT NULL DEFAULT 'medium',
  time_limit_sec  INT NOT NULL DEFAULT 600,
  is_diagnostic   TINYINT(1) NOT NULL DEFAULT 0,
  is_active       TINYINT(1) NOT NULL DEFAULT 1,
  cadence         ENUM('practice','weekly','monthly') NOT NULL DEFAULT 'practice',
  period_label    VARCHAR(40)  DEFAULT NULL,      -- "Week 3", "September"
  opens_on        DATE DEFAULT NULL,
  closes_on       DATE DEFAULT NULL,
  created_by      INT DEFAULT NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_quiz_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
  CONSTRAINT fk_quiz_topic   FOREIGN KEY (topic_id)   REFERENCES topics(id)   ON DELETE SET NULL,
  CONSTRAINT fk_quiz_creator FOREIGN KEY (created_by) REFERENCES users(id)    ON DELETE SET NULL,
  INDEX idx_quiz_subject (subject_id, is_active),
  INDEX idx_quiz_cadence (cadence, opens_on)
) ENGINE=InnoDB;

CREATE TABLE questions (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  quiz_id        INT NOT NULL,
  topic_id       INT NOT NULL,                  -- every question is topic-tagged
  question_text  TEXT NOT NULL,
  option_a       VARCHAR(400) NOT NULL,
  option_b       VARCHAR(400) NOT NULL,
  option_c       VARCHAR(400) NOT NULL,
  option_d       VARCHAR(400) NOT NULL,
  correct_option CHAR(1) NOT NULL,
  explanation    TEXT,
  difficulty     ENUM('easy','medium','hard') NOT NULL DEFAULT 'medium',
  marks          INT NOT NULL DEFAULT 1,
  expected_sec   INT NOT NULL DEFAULT 45,       -- baseline for the "time taken" signal
  source         ENUM('manual','ai') NOT NULL DEFAULT 'manual',
  CONSTRAINT fk_q_quiz  FOREIGN KEY (quiz_id)  REFERENCES quizzes(id) ON DELETE CASCADE,
  CONSTRAINT fk_q_topic FOREIGN KEY (topic_id) REFERENCES topics(id)  ON DELETE CASCADE,
  INDEX idx_q_quiz (quiz_id),
  INDEX idx_q_topic (topic_id)
) ENGINE=InnoDB;

-- ------------------------------------------------ RESULTS & PROGRESS -------
CREATE TABLE quiz_attempts (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  user_id        INT NOT NULL,
  quiz_id        INT NOT NULL,
  started_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  submitted_at   DATETIME DEFAULT NULL,
  score          INT NOT NULL DEFAULT 0,
  total_marks    INT NOT NULL DEFAULT 0,
  accuracy       DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  time_taken_sec INT NOT NULL DEFAULT 0,
  status         ENUM('in_progress','submitted','abandoned') NOT NULL DEFAULT 'in_progress',
  CONSTRAINT fk_att_user FOREIGN KEY (user_id) REFERENCES users(id)   ON DELETE CASCADE,
  CONSTRAINT fk_att_quiz FOREIGN KEY (quiz_id) REFERENCES quizzes(id) ON DELETE CASCADE,
  INDEX idx_att_user (user_id, submitted_at)
) ENGINE=InnoDB;

CREATE TABLE attempt_answers (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  attempt_id      INT NOT NULL,
  question_id     INT NOT NULL,
  topic_id        INT NOT NULL,
  selected_option CHAR(1) DEFAULT NULL,
  is_correct      TINYINT(1) NOT NULL DEFAULT 0,
  time_taken_sec  INT NOT NULL DEFAULT 0,
  CONSTRAINT fk_ans_attempt  FOREIGN KEY (attempt_id)  REFERENCES quiz_attempts(id) ON DELETE CASCADE,
  CONSTRAINT fk_ans_question FOREIGN KEY (question_id) REFERENCES questions(id)     ON DELETE CASCADE,
  CONSTRAINT fk_ans_topic    FOREIGN KEY (topic_id)    REFERENCES topics(id)        ON DELETE CASCADE,
  INDEX idx_ans_attempt (attempt_id),
  INDEX idx_ans_topic (topic_id)
) ENGINE=InnoDB;

-- Output of the AI Analysis Engine: one row per student per topic.
CREATE TABLE topic_performance (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  user_id         INT NOT NULL,
  topic_id        INT NOT NULL,
  attempts        INT NOT NULL DEFAULT 0,
  questions_seen  INT NOT NULL DEFAULT 0,
  correct_count   INT NOT NULL DEFAULT 0,
  accuracy        DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  avg_time_sec    DECIMAL(7,2) NOT NULL DEFAULT 0.00,
  speed_index     DECIMAL(5,2) NOT NULL DEFAULT 0.00,  -- 100 = at/ahead of expected pace
  consistency     DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  trend           ENUM('improving','steady','declining','new') NOT NULL DEFAULT 'new',
  mastery_score   DECIMAL(5,2) NOT NULL DEFAULT 0.00,  -- 0-100 blended score
  status          ENUM('weak','moderate','strong','unassessed') NOT NULL DEFAULT 'unassessed',
  last_attempt_at DATETIME DEFAULT NULL,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_perf (user_id, topic_id),
  CONSTRAINT fk_perf_user  FOREIGN KEY (user_id)  REFERENCES users(id)  ON DELETE CASCADE,
  CONSTRAINT fk_perf_topic FOREIGN KEY (topic_id) REFERENCES topics(id) ON DELETE CASCADE,
  INDEX idx_perf_status (user_id, status)
) ENGINE=InnoDB;

-- ------------------------------------------------------- RESOURCES --------
CREATE TABLE resources (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  topic_id    INT NOT NULL,
  title       VARCHAR(220) NOT NULL,
  type        ENUM('note','video','pdf','link','practice') NOT NULL DEFAULT 'note',
  url         VARCHAR(500) DEFAULT NULL,
  body        MEDIUMTEXT,                       -- inline notes
  description TEXT,
  difficulty  ENUM('easy','medium','hard') NOT NULL DEFAULT 'medium',
  est_minutes INT NOT NULL DEFAULT 10,
  added_by    INT DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_res_topic FOREIGN KEY (topic_id) REFERENCES topics(id) ON DELETE CASCADE,
  CONSTRAINT fk_res_addedby FOREIGN KEY (added_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_res_topic (topic_id, difficulty)
) ENGINE=InnoDB;

-- ------------------------------------------- PERSONALIZED LEARNING PLAN ----
CREATE TABLE learning_paths (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  user_id      INT NOT NULL,
  generated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  summary      TEXT,
  weak_count   INT NOT NULL DEFAULT 0,
  status       ENUM('active','superseded','completed') NOT NULL DEFAULT 'active',
  CONSTRAINT fk_path_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_path_user (user_id, status)
) ENGINE=InnoDB;

CREATE TABLE learning_path_items (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  path_id     INT NOT NULL,
  topic_id    INT NOT NULL,
  resource_id INT DEFAULT NULL,
  quiz_id     INT DEFAULT NULL,
  action_type ENUM('study','watch','read','practice','revise') NOT NULL DEFAULT 'study',
  reason      VARCHAR(300) DEFAULT NULL,
  priority    INT NOT NULL DEFAULT 1,
  sequence    INT NOT NULL DEFAULT 1,
  status      ENUM('pending','in_progress','done') NOT NULL DEFAULT 'pending',
  completed_at DATETIME DEFAULT NULL,
  CONSTRAINT fk_item_path     FOREIGN KEY (path_id)     REFERENCES learning_paths(id) ON DELETE CASCADE,
  CONSTRAINT fk_item_topic    FOREIGN KEY (topic_id)    REFERENCES topics(id)         ON DELETE CASCADE,
  CONSTRAINT fk_item_resource FOREIGN KEY (resource_id) REFERENCES resources(id)      ON DELETE SET NULL,
  CONSTRAINT fk_item_quiz     FOREIGN KEY (quiz_id)     REFERENCES quizzes(id)        ON DELETE SET NULL,
  INDEX idx_item_path (path_id, sequence)
) ENGINE=InnoDB;

-- ----------------------------------------------------- GAMIFICATION -------
CREATE TABLE user_points (
  user_id       INT PRIMARY KEY,
  points        INT NOT NULL DEFAULT 0,
  level         INT NOT NULL DEFAULT 1,
  streak_days   INT NOT NULL DEFAULT 0,
  last_activity DATE DEFAULT NULL,
  CONSTRAINT fk_points_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE badges (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  code        VARCHAR(50) NOT NULL UNIQUE,
  name        VARCHAR(100) NOT NULL,
  description VARCHAR(255) NOT NULL,
  icon        VARCHAR(20) NOT NULL DEFAULT '*'
) ENGINE=InnoDB;

CREATE TABLE user_badges (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  user_id    INT NOT NULL,
  badge_id   INT NOT NULL,
  awarded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_user_badge (user_id, badge_id),
  CONSTRAINT fk_ub_user  FOREIGN KEY (user_id)  REFERENCES users(id)  ON DELETE CASCADE,
  CONSTRAINT fk_ub_badge FOREIGN KEY (badge_id) REFERENCES badges(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ------------------------------------- REMINDERS / NOTIFICATIONS / CHAT ----
CREATE TABLE reminders (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  user_id    INT NOT NULL,
  topic_id   INT NOT NULL,
  message    VARCHAR(300) NOT NULL,
  due_date   DATE NOT NULL,
  status     ENUM('pending','sent','done','dismissed') NOT NULL DEFAULT 'pending',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_rem_user  FOREIGN KEY (user_id)  REFERENCES users(id)  ON DELETE CASCADE,
  CONSTRAINT fk_rem_topic FOREIGN KEY (topic_id) REFERENCES topics(id) ON DELETE CASCADE,
  INDEX idx_rem_user (user_id, status, due_date)
) ENGINE=InnoDB;

CREATE TABLE notifications (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  user_id    INT NOT NULL,
  title      VARCHAR(160) NOT NULL,
  message    VARCHAR(400) NOT NULL,
  type       ENUM('info','success','warning','reminder') NOT NULL DEFAULT 'info',
  link       VARCHAR(255) DEFAULT NULL,
  is_read    TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_notif_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_notif_user (user_id, is_read)
) ENGINE=InnoDB;

CREATE TABLE chat_messages (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  user_id    INT NOT NULL,
  sender     ENUM('user','bot') NOT NULL,
  message    TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_chat_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_chat_user (user_id, created_at)
) ENGINE=InnoDB;

-- ------------------------------------------------------------- LOGS -------
CREATE TABLE activity_logs (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  user_id    INT DEFAULT NULL,
  action     VARCHAR(80) NOT NULL,
  entity     VARCHAR(60) DEFAULT NULL,
  entity_id  INT DEFAULT NULL,
  detail     VARCHAR(400) DEFAULT NULL,
  ip_address VARCHAR(45) DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_log_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_log_created (created_at)
) ENGINE=InnoDB;
