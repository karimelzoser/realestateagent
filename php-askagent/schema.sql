-- ASK CRM schema v2. MySQL 5.7+/8 or MariaDB 10.3+. Run by admin/install.php (or import by hand).
CREATE TABLE IF NOT EXISTS schema_info (k VARCHAR(40) PRIMARY KEY, v VARCHAR(190) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS admins (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(60) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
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
  api_token_hash CHAR(64) NULL,
  wa_phone_number_id VARCHAR(40) NULL,
  wa_token_enc TEXT NULL,
  wa_app_secret_enc TEXT NULL,
  wa_verify_token VARCHAR(64) NULL,
  consultant_phone VARCHAR(32) NULL,
  openai_key_enc TEXT NULL,
  chat_model VARCHAR(60) NOT NULL DEFAULT 'gpt-4o-mini',
  embedding_model VARCHAR(60) NOT NULL DEFAULT 'text-embedding-3-small',
  embedding_dims SMALLINT UNSIGNED NOT NULL DEFAULT 512,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_token (api_token_hash),
  UNIQUE KEY uq_waid (wa_phone_number_id),
  UNIQUE KEY uq_verify (wa_verify_token)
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

CREATE TABLE IF NOT EXISTS leads (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NOT NULL,
  phone VARCHAR(32) NOT NULL,
  name VARCHAR(190) NULL,
  budget_min BIGINT UNSIGNED NULL,
  budget_max BIGINT UNSIGNED NULL,
  payment_mode VARCHAR(20) NULL,
  down_payment BIGINT UNSIGNED NULL,
  areas VARCHAR(500) NULL,
  unit_type VARCHAR(40) NULL,
  purpose VARCHAR(20) NULL,
  timeline VARCHAR(190) NULL,
  notes TEXT NULL,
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
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_lead (brokerage_id, phone),
  FOREIGN KEY (brokerage_id) REFERENCES brokerages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS messages (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NOT NULL,
  lead_id INT UNSIGNED NOT NULL,
  direction ENUM('in','out') NOT NULL,
  sender ENUM('lead','agent','human') NOT NULL,
  body TEXT NOT NULL,
  wa_message_id VARCHAR(190) NULL,
  delivery VARCHAR(20) NULL,
  delivery_error VARCHAR(300) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_lead (brokerage_id, lead_id, id),
  UNIQUE KEY uq_wa (brokerage_id, wa_message_id),
  FOREIGN KEY (brokerage_id) REFERENCES brokerages(id) ON DELETE CASCADE,
  FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS system_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brokerage_id INT UNSIGNED NULL,
  level VARCHAR(10) NOT NULL,
  message VARCHAR(500) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_b (brokerage_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
