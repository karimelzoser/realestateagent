-- ASK CRM v3 schema. MySQL 5.7+/8 or MariaDB 10.3+. Run by admin/install.php, or import by hand.
-- Every table is scoped by brokerage_id except global admin/session/rate tables.

CREATE TABLE IF NOT EXISTS schema_info (k VARCHAR(40) PRIMARY KEY, v VARCHAR(190) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS admins (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(60) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  display_name VARCHAR(100) NULL,
  email VARCHAR(190) NULL,
  role ENUM('owner','manager','agent') NOT NULL DEFAULT 'owner',
  locale VARCHAR(5) NOT NULL DEFAULT 'en',
  theme VARCHAR(10) NOT NULL DEFAULT 'light',
  last_login_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- which brokerages a non-owner admin can open
CREATE TABLE IF NOT EXISTS admin_brokerages (
  admin_id INT UNSIGNED NOT NULL,
  brokerage_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (admin_id, brokerage_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS rate_hits (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  bucket VARCHAR(120) NOT NULL,
  ts INT UNSIGNED NOT NULL,
  KEY idx_bucket (bucket, ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS brokerages (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(190) NOT NULL,
  agent_name VARCHAR(100) NOT NULL DEFAULT 'Assistant',
  language_default VARCHAR(10) NOT NULL DEFAULT 'ar',
  handoff_value_egp BIGINT UNSIGNED NOT NULL DEFAULT 10000000,
  extra_instructions TEXT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  -- persona and "live agent" behaviour
  tone ENUM('warm','professional','concise') NOT NULL DEFAULT 'warm',
  dialect VARCHAR(20) NOT NULL DEFAULT 'egyptian',
  emoji_level TINYINT UNSIGNED NOT NULL DEFAULT 1,
  reply_speed ENUM('instant','human') NOT NULL DEFAULT 'human',
  max_bubbles TINYINT UNSIGNED NOT NULL DEFAULT 3,
  voice_reply TINYINT(1) NOT NULL DEFAULT 1,
  voice_name VARCHAR(20) NOT NULL DEFAULT 'alloy',
  ack_reaction TINYINT(1) NOT NULL DEFAULT 1,
  followup_enabled TINYINT(1) NOT NULL DEFAULT 1,
  followup_hours VARCHAR(60) NOT NULL DEFAULT '20,72',
  quiet_from TINYINT UNSIGNED NOT NULL DEFAULT 22,
  quiet_to TINYINT UNSIGNED NOT NULL DEFAULT 9,
  brand_color VARCHAR(9) NOT NULL DEFAULT '#0f766e',
  logo_url VARCHAR(300) NULL,
  -- credentials
  api_token_hash CHAR(64) NULL,
  consultant_phone VARCHAR(32) NULL,
  dispatch_url VARCHAR(300) NULL,
  openai_key_enc TEXT NULL,
  chat_model VARCHAR(60) NOT NULL DEFAULT 'gpt-4o-mini',
  embedding_model VARCHAR(60) NOT NULL DEFAULT 'text-embedding-3-small',
  embedding_dims SMALLINT UNSIGNED NOT NULL DEFAULT 512,
  action_modes TEXT NULL,
  vision_model VARCHAR(60) NULL,
  stt_model VARCHAR(60) NULL,
  tts_model VARCHAR(60) NULL,
  tts_provider VARCHAR(10) NULL,
  gemini_key_enc TEXT NULL,
  intake_auto_contact TINYINT(1) NOT NULL DEFAULT 0,
  routing_mode VARCHAR(12) NOT NULL DEFAULT 'off',
  routing_last_admin INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_token (api_token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- One row per connected number/page/account. A brokerage can run several.
CREATE TABLE IF NOT EXISTS channel_accounts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NOT NULL,
  channel ENUM('whatsapp','instagram','messenger') NOT NULL,
  label VARCHAR(100) NULL,
  external_id VARCHAR(80) NOT NULL,          -- WA phone_number_id, IG user id, or Page id
  token_enc TEXT NULL,                       -- Meta access token for this account
  app_secret_enc TEXT NULL,                  -- used to verify webhook signatures
  verify_token VARCHAR(64) NULL,
  manychat_key_enc TEXT NULL,                -- optional: Instagram/Messenger through ManyChat
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_ext (channel, external_id),
  UNIQUE KEY uq_verify (verify_token),
  KEY idx_b (brokerage_id),
  FOREIGN KEY (brokerage_id) REFERENCES brokerages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS developers (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NOT NULL,
  name VARCHAR(190) NOT NULL,
  notes TEXT NULL,
  UNIQUE KEY uq_dev (brokerage_id, name),
  FOREIGN KEY (brokerage_id) REFERENCES brokerages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS projects (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NOT NULL,
  developer_id INT UNSIGNED NULL,
  name VARCHAR(190) NOT NULL,
  area VARCHAR(190) NULL,
  delivery_date VARCHAR(40) NULL,
  description TEXT NULL,
  location_url VARCHAR(300) NULL,
  brochure_url VARCHAR(300) NULL,
  UNIQUE KEY uq_proj (brokerage_id, name),
  FOREIGN KEY (brokerage_id) REFERENCES brokerages(id) ON DELETE CASCADE,
  FOREIGN KEY (developer_id) REFERENCES developers(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS units (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NOT NULL,
  project_id INT UNSIGNED NOT NULL,
  code VARCHAR(80) NOT NULL,
  type VARCHAR(40) NOT NULL DEFAULT 'apartment',
  bedrooms TINYINT UNSIGNED NULL,
  size_sqm DECIMAL(8,1) NULL,
  price_egp BIGINT UNSIGNED NOT NULL,
  price_date DATE NOT NULL,
  status ENUM('available','reserved','sold') NOT NULL DEFAULT 'available',
  UNIQUE KEY uq_unit (brokerage_id, project_id, code),
  KEY idx_search (brokerage_id, status, price_egp),
  FOREIGN KEY (brokerage_id) REFERENCES brokerages(id) ON DELETE CASCADE,
  FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS payment_plans (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NOT NULL,
  project_id INT UNSIGNED NOT NULL,
  name VARCHAR(190) NOT NULL,
  down_payment_pct DECIMAL(5,2) NULL,
  years TINYINT UNSIGNED NULL,
  installment_freq VARCHAR(40) NULL,
  notes TEXT NULL,
  price_date DATE NOT NULL,
  FOREIGN KEY (brokerage_id) REFERENCES brokerages(id) ON DELETE CASCADE,
  FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS kb_docs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NOT NULL,
  developer_id INT UNSIGNED NULL,
  project_id INT UNSIGNED NULL,
  title VARCHAR(190) NOT NULL,
  doc_type VARCHAR(20) NOT NULL DEFAULT 'brochure',
  language VARCHAR(10) NULL,
  source_name VARCHAR(190) NULL,
  as_of_date DATE NULL,
  raw_text MEDIUMTEXT NOT NULL,
  chunk_count INT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_b (brokerage_id),
  FOREIGN KEY (brokerage_id) REFERENCES brokerages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS kb_chunks (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NOT NULL,
  doc_id INT UNSIGNED NOT NULL,
  ord INT UNSIGNED NOT NULL DEFAULT 0,
  developer_id INT UNSIGNED NULL,
  project_id INT UNSIGNED NULL,
  heading VARCHAR(300) NULL,
  content TEXT NOT NULL,
  norm_text MEDIUMTEXT NOT NULL,
  language VARCHAR(10) NULL,
  unit_types VARCHAR(120) NULL,
  contains_price TINYINT(1) NOT NULL DEFAULT 0,
  embedding LONGBLOB NULL,
  emb_model VARCHAR(80) NULL,
  KEY idx_b (brokerage_id),
  KEY idx_doc (doc_id),
  FOREIGN KEY (brokerage_id) REFERENCES brokerages(id) ON DELETE CASCADE,
  FOREIGN KEY (doc_id) REFERENCES kb_docs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pipeline_stages (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NOT NULL,
  stage_key VARCHAR(40) NOT NULL,
  name_en VARCHAR(80) NOT NULL,
  name_ar VARCHAR(80) NOT NULL,
  position TINYINT UNSIGNED NOT NULL DEFAULT 0,
  kind ENUM('open','won','lost') NOT NULL DEFAULT 'open',
  color VARCHAR(9) NOT NULL DEFAULT '#64748b',
  UNIQUE KEY uq_stage (brokerage_id, stage_key),
  FOREIGN KEY (brokerage_id) REFERENCES brokerages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS leads (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NOT NULL,
  phone VARCHAR(32) NOT NULL,
  name VARCHAR(190) NULL,
  email VARCHAR(190) NULL,
  budget_min BIGINT UNSIGNED NULL,
  budget_max BIGINT UNSIGNED NULL,
  payment_mode VARCHAR(20) NULL,
  down_payment BIGINT UNSIGNED NULL,
  areas VARCHAR(500) NULL,
  unit_type VARCHAR(40) NULL,
  purpose VARCHAR(20) NULL,
  timeline VARCHAR(190) NULL,
  notes TEXT NULL,
  source VARCHAR(60) NULL,
  score TINYINT UNSIGNED NOT NULL DEFAULT 0,
  stage_key VARCHAR(40) NOT NULL DEFAULT 'new',
  assigned_admin_id INT UNSIGNED NULL,
  next_action_at DATETIME NULL,
  consent_at DATETIME NULL,
  consent_source VARCHAR(190) NULL,
  opted_out TINYINT(1) NOT NULL DEFAULT 0,
  human_active TINYINT(1) NOT NULL DEFAULT 0,
  status VARCHAR(20) NOT NULL DEFAULT 'new',
  handoff_reason VARCHAR(500) NULL,
  handoff_summary TEXT NULL,
  followups_sent TINYINT UNSIGNED NOT NULL DEFAULT 0,
  last_inbound_at DATETIME NULL,
  last_outbound_at DATETIME NULL,
  speed_tracked TINYINT(1) NOT NULL DEFAULT 0,
  first_reply_secs INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_lead (brokerage_id, phone),
  KEY idx_stage (brokerage_id, stage_key),
  KEY idx_assign (brokerage_id, assigned_admin_id),
  FOREIGN KEY (brokerage_id) REFERENCES brokerages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- One conversation per lead per channel thread.
CREATE TABLE IF NOT EXISTS conversations (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NOT NULL,
  lead_id INT UNSIGNED NOT NULL,
  channel ENUM('whatsapp','instagram','messenger') NOT NULL DEFAULT 'whatsapp',
  channel_account_id INT UNSIGNED NULL,
  external_thread_id VARCHAR(190) NOT NULL,   -- WA phone digits, or IG/Messenger PSID
  mode ENUM('ai','human','paused') NOT NULL DEFAULT 'ai',
  mode_reason VARCHAR(190) NULL,
  assigned_admin_id INT UNSIGNED NULL,
  unread_count INT UNSIGNED NOT NULL DEFAULT 0,
  priority ENUM('normal','high') NOT NULL DEFAULT 'normal',
  labels VARCHAR(190) NULL,
  last_message_at DATETIME NULL,
  last_inbound_at DATETIME NULL,
  last_outbound_at DATETIME NULL,
  window_expires_at DATETIME NULL,            -- WhatsApp 24h customer service window
  last_read_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_thread (brokerage_id, channel, external_thread_id),
  KEY idx_inbox (brokerage_id, last_message_at),
  FOREIGN KEY (brokerage_id) REFERENCES brokerages(id) ON DELETE CASCADE,
  FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS messages (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NOT NULL,
  lead_id INT UNSIGNED NOT NULL,
  conversation_id INT UNSIGNED NULL,
  direction ENUM('in','out') NOT NULL,
  sender ENUM('lead','agent','human','system') NOT NULL,
  sender_admin_id INT UNSIGNED NULL,
  channel ENUM('whatsapp','instagram','messenger') NOT NULL DEFAULT 'whatsapp',
  kind ENUM('text','voice','image','document','video','location','template','reaction','system','sticker','audio') NOT NULL DEFAULT 'text',
  body TEXT NOT NULL,
  transcript TEXT NULL,                       -- voice notes: Whisper output
  caption TEXT NULL,
  media_id VARCHAR(190) NULL,
  media_mime VARCHAR(100) NULL,
  media_path VARCHAR(300) NULL,
  template_name VARCHAR(120) NULL,
  external_id VARCHAR(190) NULL,              -- provider message id
  status ENUM('received','queued','sent','delivered','read','failed') NOT NULL DEFAULT 'sent',
  error VARCHAR(300) NULL,
  meta TEXT NULL,                             -- JSON: intent, bubbles, tools, model
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_conv (brokerage_id, conversation_id, id),
  KEY idx_lead (brokerage_id, lead_id, id),
  UNIQUE KEY uq_ext (brokerage_id, external_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Paced sending queue: the webhook never sleeps, the cron drains this every minute.
CREATE TABLE IF NOT EXISTS outbox (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NOT NULL,
  conversation_id INT UNSIGNED NOT NULL,
  lead_id INT UNSIGNED NOT NULL,
  channel ENUM('whatsapp','instagram','messenger') NOT NULL,
  account_id INT UNSIGNED NULL,
  kind ENUM('text','template','voice','image','document','location','reaction','read') NOT NULL DEFAULT 'text',
  payload TEXT NOT NULL,                      -- JSON body for the provider
  send_after DATETIME NOT NULL,
  state ENUM('queued','sending','sent','failed','canceled') NOT NULL DEFAULT 'queued',
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  last_error VARCHAR(300) NULL,
  external_id VARCHAR(190) NULL,
  message_id BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_due (state, send_after),
  KEY idx_b (brokerage_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS templates (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NOT NULL,
  channel ENUM('whatsapp','instagram','messenger') NOT NULL DEFAULT 'whatsapp',
  name VARCHAR(120) NOT NULL,
  language VARCHAR(10) NOT NULL DEFAULT 'ar',
  category ENUM('marketing','utility','authentication') NOT NULL DEFAULT 'utility',
  body TEXT NOT NULL,
  footer VARCHAR(120) NULL,
  buttons TEXT NULL,
  status ENUM('approved','pending','rejected') NOT NULL DEFAULT 'approved',
  use_for ENUM('followup','reopen','handoff','any') NOT NULL DEFAULT 'any',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_tpl (brokerage_id, channel, name, language),
  FOREIGN KEY (brokerage_id) REFERENCES brokerages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lead_facts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NOT NULL,
  lead_id INT UNSIGNED NOT NULL,
  k VARCHAR(60) NOT NULL,
  v VARCHAR(500) NOT NULL,
  source VARCHAR(40) NOT NULL DEFAULT 'ai',
  confidence TINYINT UNSIGNED NOT NULL DEFAULT 80,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_fact (lead_id, k),
  KEY idx_b (brokerage_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lead_memory (
  lead_id INT UNSIGNED PRIMARY KEY,
  brokerage_id INT UNSIGNED NOT NULL,
  summary TEXT NULL,
  msg_count INT UNSIGNED NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_b (brokerage_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS viewings (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NOT NULL,
  lead_id INT UNSIGNED NOT NULL,
  project_id INT UNSIGNED NULL,
  unit_id INT UNSIGNED NULL,
  scheduled_at DATETIME NOT NULL,
  status ENUM('requested','confirmed','done','canceled','no_show') NOT NULL DEFAULT 'requested',
  consultant_name VARCHAR(100) NULL,
  notes VARCHAR(500) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_b (brokerage_id, scheduled_at),
  FOREIGN KEY (brokerage_id) REFERENCES brokerages(id) ON DELETE CASCADE,
  FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS activities (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NOT NULL,
  lead_id INT UNSIGNED NULL,
  admin_id INT UNSIGNED NULL,
  kind VARCHAR(40) NOT NULL,
  body VARCHAR(500) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_lead (brokerage_id, lead_id, id),
  KEY idx_b (brokerage_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS webhook_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NULL,
  external_id VARCHAR(190) NOT NULL,
  kind VARCHAR(40) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_ev (external_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ai_runs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NOT NULL,
  conversation_id INT UNSIGNED NULL,
  model VARCHAR(60) NULL,
  intent VARCHAR(40) NULL,
  tools_used VARCHAR(190) NULL,
  bubbles TINYINT UNSIGNED NOT NULL DEFAULT 1,
  tokens_in INT UNSIGNED NOT NULL DEFAULT 0,
  tokens_out INT UNSIGNED NOT NULL DEFAULT 0,
  latency_ms INT UNSIGNED NOT NULL DEFAULT 0,
  ok TINYINT(1) NOT NULL DEFAULT 1,
  source VARCHAR(10) NOT NULL DEFAULT 'live',
  detail MEDIUMTEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_b (brokerage_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Things the assistant wanted to do but the owner set to "ask first": replies, links, viewings.
CREATE TABLE IF NOT EXISTS pending_actions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NOT NULL,
  conversation_id INT UNSIGNED NOT NULL,
  lead_id INT UNSIGNED NOT NULL,
  kind VARCHAR(30) NOT NULL,
  payload MEDIUMTEXT NOT NULL,
  status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  note VARCHAR(300) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  decided_at DATETIME NULL,
  decided_by INT UNSIGNED NULL,
  KEY idx_pa (brokerage_id, status, id),
  FOREIGN KEY (brokerage_id) REFERENCES brokerages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS system_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NULL,
  level VARCHAR(10) NOT NULL,
  message VARCHAR(500) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_b (brokerage_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Answer-quality test runs (AI control > Eval): one run per model, one row per question.
CREATE TABLE IF NOT EXISTS eval_runs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NOT NULL,
  model VARCHAR(60) NOT NULL,
  judge VARCHAR(60) NOT NULL DEFAULT '',
  total SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_er (brokerage_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS eval_results (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  run_id INT UNSIGNED NOT NULL,
  qid VARCHAR(20) NOT NULL,
  category VARCHAR(30) NOT NULL,
  question TEXT NOT NULL,
  answer TEXT NULL,
  tools VARCHAR(190) NULL,
  grounding VARCHAR(4) NULL,
  refusal VARCHAR(4) NULL,
  dialect VARCHAR(4) NULL,
  judge_score TINYINT NULL,
  pass TINYINT(1) NOT NULL DEFAULT 0,
  notes VARCHAR(500) NULL,
  latency_ms INT UNSIGNED NOT NULL DEFAULT 0,
  UNIQUE KEY uq_er (run_id, qid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS tasks (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NOT NULL,
  lead_id INT UNSIGNED NULL,
  admin_id INT UNSIGNED NULL,
  title VARCHAR(190) NOT NULL,
  due_at DATETIME NULL,
  done_at DATETIME NULL,
  reminded_at DATETIME NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_open (brokerage_id, done_at, due_at),
  KEY idx_admin (brokerage_id, admin_id, done_at),
  KEY idx_lead (lead_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
