CREATE DATABASE IF NOT EXISTS alumni_tracer;
USE alumni_tracer;

CREATE TABLE courses (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code       VARCHAR(20)  NOT NULL UNIQUE,   -- e.g. BSIT, BSCS, BSN
  name       VARCHAR(100) NOT NULL,          -- e.g. "BS Information Technology"
  department VARCHAR(100),
  is_active  TINYINT(1)   NOT NULL DEFAULT 1,
  created_at TIMESTAMP    DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;


CREATE TABLE alumni (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  student_number VARCHAR(30)  NOT NULL UNIQUE,
  first_name     VARCHAR(80)  NOT NULL,
  middle_name    VARCHAR(80)  NULL,
  last_name      VARCHAR(80)  NOT NULL,
  email          VARCHAR(150) NOT NULL UNIQUE,
  course_id      INT UNSIGNED NOT NULL,
  batch_year     SMALLINT     NOT NULL,
  qr_token       VARCHAR(64)  NOT NULL UNIQUE,
  profile_photo  VARCHAR(255) NULL,           -- filename only; stored under assets/uploads/profiles/ (NULL = initials avatar)
  status         ENUM('pending','active','inactive','rejected','deceased') NOT NULL DEFAULT 'active',
  created_at     TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
  updated_at     TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  FOREIGN KEY (course_id) REFERENCES courses(id),

  INDEX idx_course_batch (course_id, batch_year)
) ENGINE=InnoDB;


CREATE TABLE employment (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  alumni_id       INT UNSIGNED NOT NULL,
  company_name    VARCHAR(150),
  job_title       VARCHAR(100),
  industry        VARCHAR(80),   -- IT, Healthcare, BPO, Government, etc.
  employment_type ENUM('full-time','part-time','self-employed','freelance','unemployed') NOT NULL,
  is_current      TINYINT(1)   NOT NULL DEFAULT 0,
  start_date      DATE,
  end_date        DATE,          -- NULL kung current pa rin

  FOREIGN KEY (alumni_id) REFERENCES alumni(id) ON DELETE CASCADE,
  INDEX idx_alumni_current (alumni_id, is_current)
) ENGINE=InnoDB;



CREATE TABLE qr_tokens (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  alumni_id  INT UNSIGNED NOT NULL,
  token      VARCHAR(64)  NOT NULL UNIQUE,
  purpose    ENUM('verification','event_checkin','survey','general') NOT NULL DEFAULT 'general',
  status     ENUM('active','used','expired','revoked') NOT NULL DEFAULT 'active',
  expires_at TIMESTAMP    NULL,
  used_at    TIMESTAMP    NULL,
  created_at TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,

  FOREIGN KEY (alumni_id) REFERENCES alumni(id) ON DELETE CASCADE,
  INDEX idx_token_status (token, status)
) ENGINE=InnoDB;


CREATE TABLE surveys (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  alumni_id     INT UNSIGNED NOT NULL,
  survey_year   SMALLINT     NOT NULL,
  is_employed   TINYINT(1),
  job_relevance ENUM('highly_relevant','relevant','somewhat','not_relevant') NULL,
  salary_range  ENUM('below_15k','15k_25k','25k_50k','50k_100k','above_100k') NULL,
  is_local      TINYINT(1)   COMMENT '1 = Pilipinas, 0 = abroad',
  remarks       TEXT,
  submitted_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,

  FOREIGN KEY (alumni_id) REFERENCES alumni(id) ON DELETE CASCADE,
  UNIQUE KEY uq_alumni_year (alumni_id, survey_year)
) ENGINE=InnoDB;



CREATE TABLE users (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  alumni_id     INT UNSIGNED NULL UNIQUE,
  email         VARCHAR(150) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,   
  role          ENUM('admin','alumni') NOT NULL DEFAULT 'alumni',
  last_login    TIMESTAMP    NULL,
  is_active     TINYINT(1)   NOT NULL DEFAULT 1,
  created_at    TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,

  FOREIGN KEY (alumni_id) REFERENCES alumni(id) ON DELETE SET NULL
) ENGINE=InnoDB;


-- Forgot-password links. Only a SHA-256 hash of the emailed token is stored.
-- Each link works once (used_at) and expires (expires_at, 60 minutes).
CREATE TABLE password_resets (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id    INT UNSIGNED NOT NULL,
  token_hash CHAR(64)     NOT NULL UNIQUE,
  expires_at DATETIME     NOT NULL,
  used_at    DATETIME     NULL,
  ip_address VARCHAR(45)  NULL,
  created_at DATETIME     NOT NULL,

  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_user_created (user_id, created_at)
) ENGINE=InnoDB;



CREATE TABLE forecast_logs (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  course_id      INT UNSIGNED NOT NULL,
  batch_year     SMALLINT     NOT NULL,
  predicted_rate DECIMAL(5,2) NOT NULL,
  actual_rate    DECIMAL(5,2) NULL,
  model_version  VARCHAR(30)  NOT NULL,
  generated_at   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,

  FOREIGN KEY (course_id) REFERENCES courses(id),
  UNIQUE KEY uq_course_batch (course_id, batch_year),   -- re-running a forecast updates the same row
  INDEX idx_course_batch (course_id, batch_year)
) ENGINE=InnoDB;




CREATE TABLE audit_logs (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id    INT UNSIGNED NULL,          -- NULL kung system-triggered
  table_name VARCHAR(60)  NOT NULL,
  record_id  INT UNSIGNED NOT NULL,
  action     ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  old_value  JSON NULL,
  new_value  JSON NULL,
  ip_address VARCHAR(45),
  created_at TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,

  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_table_record (table_name, record_id),
  INDEX idx_created_at   (created_at)
) ENGINE=InnoDB;

CREATE TABLE events (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(150) NOT NULL,
  description TEXT NULL,
  event_date  DATE NOT NULL,
  location    VARCHAR(150) NULL,
  status      ENUM('upcoming','ongoing','completed','cancelled') NOT NULL DEFAULT 'upcoming',
  created_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,

  INDEX idx_event_date (event_date)
) ENGINE=InnoDB;


-- One row per (event, alumni) invited. `token` is the one-time-use QR
-- code emailed to that alumni for that specific event. Scanning it flips
-- status from 'invited' to 'checked_in' and the token can't be reused.
CREATE TABLE event_attendance (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event_id       INT UNSIGNED NOT NULL,
  alumni_id      INT UNSIGNED NOT NULL,
  token          VARCHAR(64)  NOT NULL UNIQUE,
  status         ENUM('invited','checked_in') NOT NULL DEFAULT 'invited',
  invited_at     TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
  checked_in_at  TIMESTAMP    NULL,
  checked_in_by  INT UNSIGNED NULL,   -- admin user_id who performed the scan

  FOREIGN KEY (event_id)  REFERENCES events(id)  ON DELETE CASCADE,
  FOREIGN KEY (alumni_id) REFERENCES alumni(id)  ON DELETE CASCADE,
  FOREIGN KEY (checked_in_by) REFERENCES users(id) ON DELETE SET NULL,
  UNIQUE KEY uq_event_alumni (event_id, alumni_id),
  INDEX idx_event (event_id),
  INDEX idx_token (token)
) ENGINE=InnoDB;


-- Job openings the admin posts, emailed out to unemployed alumni
-- filtered by course (or all courses if course_id is NULL).
CREATE TABLE job_postings (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  title           VARCHAR(150) NOT NULL,
  company         VARCHAR(150) NOT NULL,
  description     TEXT NULL,
  location        VARCHAR(150) NULL,
  employment_type ENUM('full-time','part-time','contract','freelance') NOT NULL DEFAULT 'full-time',
  course_id       INT UNSIGNED NULL,   -- NULL = all courses
  sent_count      INT UNSIGNED NOT NULL DEFAULT 0,
  posted_by       INT UNSIGNED NULL,
  created_at      TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,

  FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE SET NULL,
  FOREIGN KEY (posted_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_course (course_id)
) ENGINE=InnoDB;


-- =====================================================================
-- UPGRADING AN EXISTING DATABASE (not needed for a fresh install)
-- Everything above already includes these changes. If your database was
-- created from an OLDER version of this file, run only the lines you are
-- missing, one at a time (each fails harmlessly if it was already applied):
--
-- 1) Self-registration approval queue (adds 'pending' and 'rejected'):
--    ALTER TABLE alumni MODIFY COLUMN status
--      ENUM('pending','active','inactive','rejected','deceased') NOT NULL DEFAULT 'active';
--
-- 2) Alumni profile photo:
--    ALTER TABLE alumni ADD COLUMN profile_photo VARCHAR(255) NULL AFTER qr_token;
--
-- 3) One forecast row per course + batch year
--    (first remove duplicates, e.g.  DELETE FROM forecast_logs;):
--    ALTER TABLE forecast_logs ADD UNIQUE KEY uq_course_batch (course_id, batch_year);
--
-- 4) Forgot password: create the password_resets table (definition above).
-- =====================================================================


-- Which courses an event is for (no rows = open to every course).
-- admin/events.php also creates this automatically if it is missing.
CREATE TABLE IF NOT EXISTS event_courses (
  event_id  INT UNSIGNED NOT NULL,
  course_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (event_id, course_id),
  FOREIGN KEY (event_id)  REFERENCES events(id)  ON DELETE CASCADE,
  FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE
) ENGINE=InnoDB;


-- "Still studying" survey answer. The pages add these columns automatically the
-- first time a logged-in user opens any page (auth_guard.php). Run them by hand
-- only if you prefer, one at a time:
--   ALTER TABLE alumni  ADD COLUMN is_studying TINYINT(1) NOT NULL DEFAULT 0;
--   ALTER TABLE surveys ADD COLUMN is_studying TINYINT(1) NOT NULL DEFAULT 0;
--   ALTER TABLE surveys ADD COLUMN unemployed_reason VARCHAR(30) NULL;
