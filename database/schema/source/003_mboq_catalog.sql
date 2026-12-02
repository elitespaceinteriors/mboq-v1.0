CREATE TABLE IF NOT EXISTS mboq_catalog_items (
  id VARCHAR(80) PRIMARY KEY,
  organization_id VARCHAR(80) NOT NULL,
  category_id VARCHAR(80) NULL,
  category_name VARCHAR(255) NULL,
  spec_id VARCHAR(80) NULL,
  title VARCHAR(500) NOT NULL,
  description MEDIUMTEXT NULL,
  unit VARCHAR(40) NOT NULL,
  current_rate DECIMAL(18,4) NULL,
  historical_max DECIMAL(18,4) NULL,
  manual_lock TINYINT(1) NOT NULL DEFAULT 0,
  status VARCHAR(80) NOT NULL DEFAULT 'Review',
  condition_source VARCHAR(255) NULL,
  source_sha256 CHAR(64) NOT NULL,
  created_at DATETIME(6) NULL,
  updated_at DATETIME(6) NULL,
  INDEX idx_mboq_catalog_org_category (organization_id, category_id),
  INDEX idx_mboq_catalog_org_title (organization_id, title(191)),
  INDEX idx_mboq_catalog_source (source_sha256)
);

CREATE TABLE IF NOT EXISTS mboq_catalog_rate_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  legacy_event_id VARCHAR(120) NOT NULL,
  item_id VARCHAR(80) NOT NULL,
  previous_rate DECIMAL(18,4) NULL,
  new_rate DECIMAL(18,4) NULL,
  action VARCHAR(120) NOT NULL,
  legacy_actor VARCHAR(255) NULL,
  reason VARCHAR(1000) NULL,
  created_at DATETIME(6) NULL,
  source_sha256 CHAR(64) NOT NULL,
  UNIQUE KEY uq_mboq_rate_legacy_event (source_sha256, legacy_event_id),
  INDEX idx_mboq_rate_item (item_id, created_at),
  INDEX idx_mboq_rate_source (source_sha256)
);

CREATE TABLE IF NOT EXISTS mboq_rate_proposals (
  id CHAR(36) PRIMARY KEY,
  organization_id VARCHAR(80) NOT NULL,
  item_id VARCHAR(80) NOT NULL,
  proposed_rate DECIMAL(18,4) NOT NULL,
  status ENUM('proposed','approved','rejected') NOT NULL DEFAULT 'proposed',
  reason VARCHAR(1000) NOT NULL,
  requested_by_subject VARCHAR(255) NOT NULL,
  requested_by_name VARCHAR(255) NOT NULL,
  reviewed_by_subject VARCHAR(255) NULL,
  reviewed_by_name VARCHAR(255) NULL,
  reviewed_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  source_sha256 CHAR(64) NOT NULL,
  INDEX idx_mboq_proposal_org_status (organization_id, status, created_at),
  INDEX idx_mboq_proposal_item (item_id, created_at)
);
