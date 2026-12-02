CREATE TABLE IF NOT EXISTS app_users (
  id CHAR(36) PRIMARY KEY,
  external_subject VARCHAR(255) NOT NULL UNIQUE,
  email VARCHAR(320) NOT NULL,
  display_name VARCHAR(255) NOT NULL,
  role ENUM('admin','manager','member') NOT NULL DEFAULT 'member',
  status ENUM('active','disabled') NOT NULL DEFAULT 'active',
  created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6)
);

CREATE TABLE IF NOT EXISTS suppliers (
  id CHAR(36) PRIMARY KEY,
  name VARCHAR(255) NOT NULL,
  email VARCHAR(320) NULL,
  phone VARCHAR(64) NULL,
  status ENUM('active','archived') NOT NULL DEFAULT 'active',
  created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6)
);

CREATE TABLE IF NOT EXISTS clients (
  id CHAR(36) PRIMARY KEY,
  name VARCHAR(255) NOT NULL,
  email VARCHAR(320) NULL,
  phone VARCHAR(64) NULL,
  status ENUM('active','archived') NOT NULL DEFAULT 'active',
  created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6)
);

CREATE TABLE IF NOT EXISTS boq_items (
  id CHAR(36) PRIMARY KEY,
  code VARCHAR(80) NOT NULL UNIQUE,
  name VARCHAR(255) NOT NULL,
  specification TEXT NULL,
  unit VARCHAR(40) NOT NULL,
  category VARCHAR(120) NULL,
  source_ref VARCHAR(500) NULL,
  created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6)
);

CREATE TABLE IF NOT EXISTS boq_item_rates (
  id CHAR(36) PRIMARY KEY,
  item_id CHAR(36) NOT NULL,
  rate DECIMAL(18,4) NOT NULL,
  currency CHAR(3) NOT NULL DEFAULT 'INR',
  valid_from DATE NOT NULL,
  valid_to DATE NULL,
  source_ref VARCHAR(500) NULL,
  created_by CHAR(36) NULL,
  created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  CONSTRAINT fk_rate_item FOREIGN KEY (item_id) REFERENCES boq_items(id),
  CONSTRAINT fk_rate_user FOREIGN KEY (created_by) REFERENCES app_users(id),
  INDEX idx_rate_item_date (item_id, valid_from)
);

CREATE TABLE IF NOT EXISTS quotations (
  id CHAR(36) PRIMARY KEY,
  number VARCHAR(80) NOT NULL UNIQUE,
  client_id CHAR(36) NOT NULL,
  status ENUM('draft','submitted','approved','rejected','archived') NOT NULL DEFAULT 'draft',
  active_revision_id CHAR(36) NULL,
  created_by CHAR(36) NOT NULL,
  created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  FOREIGN KEY (client_id) REFERENCES clients(id),
  FOREIGN KEY (created_by) REFERENCES app_users(id)
);

CREATE TABLE IF NOT EXISTS quotation_revisions (
  id CHAR(36) PRIMARY KEY,
  quotation_id CHAR(36) NOT NULL,
  revision_number INT NOT NULL,
  subtotal DECIMAL(18,4) NOT NULL DEFAULT 0,
  tax DECIMAL(18,4) NOT NULL DEFAULT 0,
  total DECIMAL(18,4) NOT NULL DEFAULT 0,
  snapshot_json JSON NOT NULL,
  created_by CHAR(36) NOT NULL,
  created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  UNIQUE KEY uq_quote_revision (quotation_id, revision_number),
  FOREIGN KEY (quotation_id) REFERENCES quotations(id),
  FOREIGN KEY (created_by) REFERENCES app_users(id)
);

CREATE TABLE IF NOT EXISTS purchase_orders (
  id CHAR(36) PRIMARY KEY,
  number VARCHAR(80) NOT NULL UNIQUE,
  supplier_id CHAR(36) NOT NULL,
  quotation_id CHAR(36) NULL,
  status ENUM('draft','submitted','approved','received','cancelled') NOT NULL DEFAULT 'draft',
  snapshot_json JSON NOT NULL,
  created_by CHAR(36) NOT NULL,
  created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  FOREIGN KEY (supplier_id) REFERENCES suppliers(id),
  FOREIGN KEY (quotation_id) REFERENCES quotations(id),
  FOREIGN KEY (created_by) REFERENCES app_users(id)
);

CREATE TABLE IF NOT EXISTS file_records (
  id CHAR(36) PRIMARY KEY,
  provider ENUM('sharepoint','onedrive','local') NOT NULL,
  provider_file_id VARCHAR(500) NOT NULL,
  name VARCHAR(255) NOT NULL,
  content_hash VARCHAR(128) NULL,
  owner_subject VARCHAR(255) NULL,
  metadata_json JSON NOT NULL,
  created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  UNIQUE KEY uq_provider_file (provider, provider_file_id)
);

CREATE TABLE IF NOT EXISTS audit_events (
  id CHAR(36) PRIMARY KEY,
  actor_user_id CHAR(36) NULL,
  action VARCHAR(120) NOT NULL,
  entity_type VARCHAR(120) NOT NULL,
  entity_id CHAR(36) NULL,
  request_id VARCHAR(120) NOT NULL,
  summary_json JSON NOT NULL,
  created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  FOREIGN KEY (actor_user_id) REFERENCES app_users(id),
  INDEX idx_audit_entity (entity_type, entity_id),
  INDEX idx_audit_time (created_at)
);

CREATE TABLE IF NOT EXISTS migration_runs (
  version VARCHAR(120) PRIMARY KEY,
  checksum VARCHAR(128) NOT NULL,
  applied_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
);
