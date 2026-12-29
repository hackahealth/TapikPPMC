-- تاپیک — سامانه پایش و کنترل پیشرفت پروژه
-- طراحی و توسعه: یعقوب طیبی
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(60) NOT NULL UNIQUE,
  full_name VARCHAR(150) NOT NULL,
  mobile VARCHAR(15) NULL,
  email VARCHAR(150) NULL,
  organization VARCHAR(150) NULL,
  role ENUM('admin','controller','inspector','employer','applicant') NOT NULL DEFAULT 'applicant',
  password_hash VARCHAR(255) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  session_version INT UNSIGNED NOT NULL DEFAULT 1,
  bale_blocked TINYINT(1) NOT NULL DEFAULT 0,
  bale_verified VARCHAR(80) NULL,
  telegram_blocked TINYINT(1) NOT NULL DEFAULT 0,
  telegram_verified VARCHAR(80) NULL,
  bale_chat_id VARCHAR(40) NULL,
  telegram_chat_id VARCHAR(40) NULL,
  photos_prestamped TINYINT(1) NOT NULL DEFAULT 0,
  last_login_at DATETIME NULL,
  last_login_ip VARCHAR(45) NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL,
  KEY idx_users_mobile (mobile),
  KEY idx_users_role (role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ip VARCHAR(45) NOT NULL,
  username VARCHAR(100) NOT NULL,
  success TINYINT(1) NOT NULL,
  created_at DATETIME NOT NULL,
  KEY idx_la_ip (ip, created_at),
  KEY idx_la_user (username, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS projects (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(30) NOT NULL UNIQUE,
  row_no INT NULL,
  name VARCHAR(200) NOT NULL,
  logo_path VARCHAR(255) NULL,
  investor VARCHAR(200) NOT NULL,
  permit_no VARCHAR(60) NULL,
  contract_type VARCHAR(100) NULL,
  county VARCHAR(60) NULL,
  location_desc VARCHAR(255) NULL,
  substation VARCHAR(100) NULL,
  voltage_kv DECIMAL(6,1) NULL,
  capacity_mw DECIMAL(9,3) NOT NULL DEFAULT 0,
  operating_mw DECIMAL(9,3) NULL,
  connection_permit_validity VARCHAR(40) NULL,
  lat DECIMAL(10,7) NULL,
  lng DECIMAL(10,7) NULL,
  polygon_geojson MEDIUMTEXT NULL,
  area_ha DECIMAL(10,2) NULL,
  monitoring_paused TINYINT(1) NOT NULL DEFAULT 0,
  location_approved_by INT UNSIGNED NULL,
  location_approved_at DATETIME NULL,
  geofence_margin_m INT NOT NULL DEFAULT 200,
  employer_rep_name VARCHAR(150) NULL,
  employer_rep_mobile VARCHAR(15) NULL,
  applicant_rep_name VARCHAR(150) NULL,
  applicant_rep_mobile VARCHAR(60) NULL,
  epc_contractor VARCHAR(200) NULL,
  start_date DATE NULL,
  cod_planned DATE NULL,
  forecast_override_date DATE NULL,
  status ENUM('development','site_prep','construction','grid','partial','operating','suspended') NOT NULL DEFAULT 'development',
  notes TEXT NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL,
  KEY idx_projects_county (county),
  KEY idx_projects_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_members (
  project_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  member_role VARCHAR(40) NOT NULL DEFAULT 'member',
  created_at DATETIME NOT NULL,
  PRIMARY KEY (project_id, user_id),
  KEY idx_pm_user (user_id),
  CONSTRAINT fk_pm_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_pm_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS wbs_items (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(20) NOT NULL UNIQUE,
  parent_code VARCHAR(20) NULL,
  title VARCHAR(255) NOT NULL,
  weight DECIMAL(7,3) NOT NULL DEFAULT 0,
  evidence_type ENUM('paper','design','procurement','inspection') NULL,
  evidence_hint VARCHAR(500) NULL,
  level TINYINT NOT NULL DEFAULT 1,
  sort_order INT NOT NULL DEFAULT 0,
  is_leaf TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- copy of the contract WBS per project (weights can be adjusted per project with approval)
CREATE TABLE IF NOT EXISTS project_wbs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  wbs_code VARCHAR(20) NOT NULL,
  weight DECIMAL(7,3) NOT NULL,
  approved_progress DECIMAL(6,2) NOT NULL DEFAULT 0,
  claimed_progress DECIMAL(6,2) NOT NULL DEFAULT 0,
  planned_start DATE NULL,
  planned_finish DATE NULL,
  actual_start DATE NULL,
  actual_finish DATE NULL,
  updated_at DATETIME NULL,
  UNIQUE KEY uq_pw (project_id, wbs_code),
  CONSTRAINT fk_pw_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
  `key` VARCHAR(80) PRIMARY KEY,
  `value` MEDIUMTEXT NULL,
  updated_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- append-only, hash-chained log (non-repudiation)
CREATE TABLE IF NOT EXISTS activity_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  created_at DATETIME NOT NULL,
  user_id INT UNSIGNED NULL,
  action VARCHAR(60) NOT NULL,
  entity VARCHAR(40) NULL,
  entity_id VARCHAR(40) NULL,
  details TEXT NULL,
  ip VARCHAR(45) NULL,
  prev_hash CHAR(64) NOT NULL,
  hash CHAR(64) NOT NULL,
  KEY idx_al_entity (entity, entity_id),
  KEY idx_al_user (user_id),
  KEY idx_al_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sms_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  driver VARCHAR(30) NOT NULL,
  recipients TEXT NOT NULL,
  purpose VARCHAR(40) NOT NULL,
  body TEXT NOT NULL,
  ok TINYINT(1) NOT NULL,
  response VARCHAR(500) NULL,
  ref VARCHAR(80) NULL,
  created_at DATETIME NOT NULL,
  KEY idx_sms_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS otp_codes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NULL,
  mobile VARCHAR(15) NOT NULL,
  purpose VARCHAR(40) NOT NULL,
  code_hash CHAR(64) NOT NULL,
  ref_entity VARCHAR(40) NULL,
  ref_id VARCHAR(40) NULL,
  attempts TINYINT NOT NULL DEFAULT 0,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  KEY idx_otp_mobile (mobile, purpose)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===================== نسخه ۲ =====================

-- MDL template (standard design document list)
CREATE TABLE IF NOT EXISTS mdl_templates (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  discipline VARCHAR(4) NOT NULL,
  doc_type VARCHAR(6) NOT NULL,
  title VARCHAR(255) NOT NULL,
  wbs_code VARCHAR(20) NOT NULL,
  capacity_min_mw DECIMAL(9,3) NOT NULL DEFAULT 0,
  sort_order INT NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS documents (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  wbs_code VARCHAR(20) NOT NULL,
  category ENUM('paper','design','procurement','inspection') NOT NULL,
  mdl_code VARCHAR(60) NULL,
  discipline VARCHAR(4) NULL,
  doc_type VARCHAR(6) NULL,
  title VARCHAR(255) NOT NULL,
  status ENUM('planned','draft','submitted','approved','approved_comments','revise','rejected','void') NOT NULL DEFAULT 'draft',
  review_code CHAR(1) NULL,
  current_rev INT NOT NULL DEFAULT 0,
  claimed_progress DECIMAL(6,2) NULL,
  approved_progress DECIMAL(6,2) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL,
  UNIQUE KEY uq_doc_mdl (project_id, mdl_code),
  KEY idx_doc_proj (project_id, wbs_code),
  KEY idx_doc_status (status),
  CONSTRAINT fk_doc_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS document_revisions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  document_id INT UNSIGNED NOT NULL,
  rev_no INT NOT NULL,
  note TEXT NULL,
  claimed_progress DECIMAL(6,2) NULL,
  submitted_by INT UNSIGNED NULL,
  submitted_at DATETIME NULL,
  otp_id BIGINT UNSIGNED NULL,
  signature_hash CHAR(64) NULL,
  status ENUM('draft','submitted','reviewed') NOT NULL DEFAULT 'draft',
  review_code CHAR(1) NULL,
  review_note TEXT NULL,
  checklist_json TEXT NULL,
  approved_progress DECIMAL(6,2) NULL,
  reviewed_by INT UNSIGNED NULL,
  reviewed_at DATETIME NULL,
  UNIQUE KEY uq_rev (document_id, rev_no),
  CONSTRAINT fk_rev_doc FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS document_files (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  revision_id INT UNSIGNED NOT NULL,
  kind ENUM('native','pdf','attachment') NOT NULL,
  original_name VARCHAR(255) NOT NULL,
  stored_path VARCHAR(255) NOT NULL,
  size BIGINT UNSIGNED NOT NULL,
  mime VARCHAR(120) NULL,
  sha256 CHAR(64) NOT NULL,
  uploaded_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  KEY idx_df_rev (revision_id),
  CONSTRAINT fk_df_rev FOREIGN KEY (revision_id) REFERENCES document_revisions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS document_comments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  document_id INT UNSIGNED NOT NULL,
  revision_id INT UNSIGNED NULL,
  user_id INT UNSIGNED NOT NULL,
  body TEXT NOT NULL,
  created_at DATETIME NOT NULL,
  KEY idx_dc_doc (document_id),
  CONSTRAINT fk_dc_doc FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- field inspections
CREATE TABLE IF NOT EXISTS checklist_items (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  wbs_code VARCHAR(20) NOT NULL,
  text VARCHAR(255) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  KEY idx_ci_wbs (wbs_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS visit_plans (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  period CHAR(7) NOT NULL,
  project_id INT UNSIGNED NOT NULL,
  inspector_id INT UNSIGNED NULL,
  planned_date DATE NOT NULL,
  priority TINYINT NOT NULL DEFAULT 1,
  status ENUM('draft','approved','done','missed','cancelled') NOT NULL DEFAULT 'draft',
  auto TINYINT(1) NOT NULL DEFAULT 1,
  note VARCHAR(255) NULL,
  created_at DATETIME NOT NULL,
  KEY idx_vp_period (period),
  KEY idx_vp_insp (inspector_id, planned_date),
  CONSTRAINT fk_vp_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS visits (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  inspector_id INT UNSIGNED NOT NULL,
  plan_id INT UNSIGNED NULL,
  source VARCHAR(10) NOT NULL DEFAULT 'web',
  checkin_at DATETIME NOT NULL,
  checkin_lat DECIMAL(10,7) NOT NULL,
  checkin_lng DECIMAL(10,7) NOT NULL,
  checkin_accuracy DECIMAL(8,1) NULL,
  inside TINYINT(1) NOT NULL,
  distance_m INT NULL,
  last_lat DECIMAL(10,7) NULL,
  last_lng DECIMAL(10,7) NULL,
  last_loc_at DATETIME NULL,
  checkout_at DATETIME NULL,
  summary TEXT NULL,
  status ENUM('open','submitted','approved','quarantined','rejected') NOT NULL DEFAULT 'open',
  rep_confirm_name VARCHAR(150) NULL,
  rep_confirm_mobile VARCHAR(15) NULL,
  rep_confirm_otp_id BIGINT UNSIGNED NULL,
  rep_confirmed_at DATETIME NULL,
  reviewed_by INT UNSIGNED NULL,
  reviewed_at DATETIME NULL,
  review_note TEXT NULL,
  created_at DATETIME NOT NULL,
  KEY idx_v_proj (project_id, checkin_at),
  KEY idx_v_insp (inspector_id, status),
  CONSTRAINT fk_v_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS visit_media (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  visit_id INT UNSIGNED NULL,
  project_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  type ENUM('photo','video','audio','text','file') NOT NULL,
  stored_path VARCHAR(255) NULL,
  original_name VARCHAR(255) NULL,
  size BIGINT UNSIGNED NULL,
  sha256 CHAR(64) NULL,
  body TEXT NULL,
  lat DECIMAL(10,7) NULL,
  lng DECIMAL(10,7) NULL,
  taken_at DATETIME NOT NULL,
  utm VARCHAR(40) NULL,
  stamped TINYINT(1) NOT NULL DEFAULT 0,
  inside TINYINT(1) NOT NULL DEFAULT 0,
  quarantine ENUM('none','pending','approved','rejected') NOT NULL DEFAULT 'none',
  quarantine_reason VARCHAR(255) NULL,
  wbs_code VARCHAR(20) NULL,
  source VARCHAR(10) NOT NULL DEFAULT 'web',
  transcript MEDIUMTEXT NULL,
  ai_status VARCHAR(10) NULL,
  ai_error VARCHAR(255) NULL,
  decided_by INT UNSIGNED NULL,
  decided_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  KEY idx_vm_visit (visit_id),
  KEY idx_vm_q (quarantine),
  KEY idx_vm_proj (project_id),
  CONSTRAINT fk_vm_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS visit_checks (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  visit_id INT UNSIGNED NOT NULL,
  checklist_item_id INT UNSIGNED NULL,
  wbs_code VARCHAR(20) NOT NULL,
  text VARCHAR(255) NOT NULL,
  result ENUM('ok','nok','na') NOT NULL DEFAULT 'na',
  observed_progress DECIMAL(6,2) NULL,
  note VARCHAR(500) NULL,
  UNIQUE KEY uq_vc (visit_id, checklist_item_id),
  CONSTRAINT fk_vc_visit FOREIGN KEY (visit_id) REFERENCES visits(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Explicit evidence links for checklist observations; never approve the underlying media.
CREATE TABLE IF NOT EXISTS visit_check_media (
  check_id INT UNSIGNED NOT NULL,
  media_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (check_id, media_id),
  CONSTRAINT fk_vcm_check FOREIGN KEY (check_id) REFERENCES visit_checks(id) ON DELETE CASCADE,
  CONSTRAINT fk_vcm_media FOREIGN KEY (media_id) REFERENCES visit_media(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- bot
CREATE TABLE IF NOT EXISTS bot_links (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  code CHAR(8) NOT NULL UNIQUE,
  expires_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bot_state (
  platform VARCHAR(10) NOT NULL,
  chat_id VARCHAR(40) NOT NULL,
  user_id INT UNSIGNED NULL,
  state VARCHAR(40) NULL,
  data TEXT NULL,
  last_lat DECIMAL(10,7) NULL,
  last_lng DECIMAL(10,7) NULL,
  last_loc_at DATETIME NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (platform, chat_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- schedules
CREATE TABLE IF NOT EXISTS schedules (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  kind ENUM('baseline','recovery') NOT NULL DEFAULT 'baseline',
  version INT NOT NULL DEFAULT 1,
  source VARCHAR(10) NOT NULL DEFAULT 'manual',
  source_file VARCHAR(255) NULL,
  status ENUM('draft','submitted','approved','rejected','superseded') NOT NULL DEFAULT 'draft',
  note TEXT NULL,
  review_note TEXT NULL,
  cod_date DATE NULL,
  submitted_by INT UNSIGNED NULL,
  submitted_at DATETIME NULL,
  reviewed_by INT UNSIGNED NULL,
  reviewed_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  KEY idx_sch_proj (project_id, status),
  CONSTRAINT fk_sch_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS schedule_items (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  schedule_id INT UNSIGNED NOT NULL,
  wbs_code VARCHAR(20) NOT NULL,
  planned_start DATE NOT NULL,
  planned_finish DATE NOT NULL,
  source_ref VARCHAR(255) NULL,
  UNIQUE KEY uq_si (schedule_id, wbs_code),
  CONSTRAINT fk_si_sch FOREIGN KEY (schedule_id) REFERENCES schedules(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS progress_snapshots (
  project_id INT UNSIGNED NOT NULL,
  snap_date DATE NOT NULL,
  planned DECIMAL(6,2) NULL,
  actual DECIMAL(6,2) NOT NULL,
  claimed DECIMAL(6,2) NOT NULL,
  spi DECIMAL(6,3) NULL,
  PRIMARY KEY (project_id, snap_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS warnings (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  rule VARCHAR(40) NOT NULL,
  level ENUM('yellow','red') NOT NULL,
  message VARCHAR(500) NOT NULL,
  first_seen DATETIME NOT NULL,
  last_seen DATETIME NOT NULL,
  resolved_at DATETIME NULL,
  notified TINYINT(1) NOT NULL DEFAULT 0,
  KEY idx_w_open (resolved_at, level),
  KEY idx_w_proj (project_id, rule),
  CONSTRAINT fk_w_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS forecasts (
  project_id INT UNSIGNED PRIMARY KEY,
  computed_at DATETIME NOT NULL,
  forecast_cod DATE NULL,
  category ENUM('certain','likely','unlikely') NOT NULL,
  method_rate DATE NULL,
  method_spi DATE NULL,
  method_gate DATE NULL,
  remaining_mw DECIMAL(9,3) NOT NULL,
  notes VARCHAR(500) NULL,
  CONSTRAINT fk_fc_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- satellite
CREATE TABLE IF NOT EXISTS satellite_images (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  source VARCHAR(30) NOT NULL,
  captured_at DATE NOT NULL,
  resolution_m DECIMAL(6,2) NULL,
  cloud_pct DECIMAL(5,2) NULL,
  stored_path VARCHAR(255) NOT NULL,
  sha256 CHAR(64) NOT NULL,
  bbox VARCHAR(120) NOT NULL,
  note VARCHAR(255) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  report_status VARCHAR(16) NOT NULL DEFAULT 'pending',
  report_reviewed_by INT UNSIGNED NULL,
  report_reviewed_at DATETIME NULL,
  KEY idx_sat_proj (project_id, captured_at),
  CONSTRAINT fk_sat_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- reports
CREATE TABLE IF NOT EXISTS report_templates (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  scope ENUM('project','overall') NOT NULL DEFAULT 'project',
  sections_json MEDIUMTEXT NOT NULL,
  is_approved TINYINT(1) NOT NULL DEFAULT 0,
  updated_by INT UNSIGNED NULL,
  updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS reports (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NULL,
  template_id INT UNSIGNED NOT NULL,
  period CHAR(7) NOT NULL,
  title VARCHAR(255) NOT NULL,
  status ENUM('draft','review','approved','published') NOT NULL DEFAULT 'draft',
  data_json MEDIUMTEXT NULL,
  content_json MEDIUMTEXT NULL,
  ai_provider VARCHAR(30) NULL,
  prepared_by INT UNSIGNED NULL,
  review_assignee_id INT UNSIGNED NULL,
  approved_by INT UNSIGNED NULL,
  approved_name VARCHAR(150) NULL,
  approved_at DATETIME NULL,
  published_at DATETIME NULL,
  content_sha256 CHAR(64) NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL,
  KEY idx_rep (project_id, period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- API
CREATE TABLE IF NOT EXISTS api_tokens (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  scopes VARCHAR(255) NOT NULL DEFAULT 'read',
  last_used_at DATETIME NULL,
  revoked_at DATETIME NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- backups
CREATE TABLE IF NOT EXISTS backups (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  kind ENUM('daily','monthly','manual') NOT NULL,
  file_name VARCHAR(255) NOT NULL,
  size BIGINT UNSIGNED NOT NULL DEFAULT 0,
  sha256 CHAR(64) NULL,
  files_count INT NOT NULL DEFAULT 0,
  destinations VARCHAR(255) NULL,
  status ENUM('ok','partial','failed') NOT NULL,
  message TEXT NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- inspection minutes (صورتجلسه بازدید) — template editable from the admin panel
CREATE TABLE IF NOT EXISTS minutes_templates (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  definition_json MEDIUMTEXT NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 0,
  updated_by INT UNSIGNED NULL,
  updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS visit_minutes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  visit_id INT UNSIGNED NOT NULL UNIQUE,
  template_id INT UNSIGNED NULL,
  definition_json MEDIUMTEXT NOT NULL,
  values_json MEDIUMTEXT NOT NULL,
  minutes_no VARCHAR(60) NOT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL,
  CONSTRAINT fk_vmin_visit FOREIGN KEY (visit_id) REFERENCES visits(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- periodic progress reports filled online (or from the base MSP) by the applicant, with evidence files; locked after confirmation
CREATE TABLE IF NOT EXISTS progress_reports (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  report_no INT NOT NULL,
  report_date DATE NOT NULL,
  status ENUM('draft','submitted','reviewed','returned') NOT NULL DEFAULT 'draft',
  source VARCHAR(10) NOT NULL DEFAULT 'online',
  msp_file VARCHAR(255) NULL,
  msp_sha256 CHAR(64) NULL,
  note TEXT NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  submitted_by INT UNSIGNED NULL,
  submitted_at DATETIME NULL,
  otp_id BIGINT UNSIGNED NULL,
  signature_hash CHAR(64) NULL,
  reviewed_by INT UNSIGNED NULL,
  reviewed_at DATETIME NULL,
  review_note TEXT NULL,
  UNIQUE KEY uq_pr_no (project_id, report_no),
  KEY idx_pr_status (status),
  CONSTRAINT fk_pr_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS progress_report_items (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id INT UNSIGNED NOT NULL,
  wbs_code VARCHAR(20) NOT NULL,
  prev_progress DECIMAL(6,2) NOT NULL DEFAULT 0,
  claimed_progress DECIMAL(6,2) NULL,
  actual_start DATE NULL,
  actual_finish DATE NULL,
  note VARCHAR(1000) NULL,
  approved_progress DECIMAL(6,2) NULL,
  review_note VARCHAR(500) NULL,
  UNIQUE KEY uq_pri (report_id, wbs_code),
  CONSTRAINT fk_pri_report FOREIGN KEY (report_id) REFERENCES progress_reports(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS progress_report_files (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id INT UNSIGNED NOT NULL,
  wbs_code VARCHAR(20) NULL,
  original_name VARCHAR(255) NOT NULL,
  stored_path VARCHAR(255) NOT NULL,
  size BIGINT UNSIGNED NOT NULL,
  mime VARCHAR(120) NULL,
  sha256 CHAR(64) NOT NULL,
  uploaded_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  KEY idx_prf_report (report_id, wbs_code),
  CONSTRAINT fk_prf_report FOREIGN KEY (report_id) REFERENCES progress_reports(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_liaisons (
  project_id INT UNSIGNED PRIMARY KEY,
  owner_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  mobile VARCHAR(15) NOT NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS visit_reminders (
  plan_id INT UNSIGNED NOT NULL,
  planned_date DATE NOT NULL,
  inspector_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  channel VARCHAR(10) NOT NULL,
  result VARCHAR(12) NOT NULL DEFAULT 'pending',
  created_at DATETIME NOT NULL,
  PRIMARY KEY(plan_id,planned_date,inspector_id,user_id,channel),
  FOREIGN KEY(plan_id) REFERENCES visit_plans(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Immutable direct field approvals; deliberately separate from applicant claims.
CREATE TABLE IF NOT EXISTS field_progress_approvals (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  visit_id INT UNSIGNED NULL,
  source VARCHAR(24) NOT NULL DEFAULT 'visit',
  wbs_code VARCHAR(20) NOT NULL,
  observed_date DATE NOT NULL,
  request_id VARCHAR(64) NOT NULL,
  token_id BIGINT UNSIGNED NULL,
  approved_progress DECIMAL(6,2) NOT NULL,
  previous_progress DECIMAL(6,2) NOT NULL,
  reason VARCHAR(1000) NOT NULL,
  approved_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_fpa_retry (project_id,request_id,wbs_code),
  KEY idx_fpa_latest (project_id,wbs_code,id),
  CONSTRAINT fk_fpa_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
