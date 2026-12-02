CREATE TABLE IF NOT EXISTS mboq_quotations (
  id VARCHAR(80) NOT NULL PRIMARY KEY,
  organization_id VARCHAR(120) NOT NULL,
  client_name VARCHAR(255) NULL,
  project_name VARCHAR(255) NULL,
  revision INT NOT NULL DEFAULT 0,
  parent_id VARCHAR(80) NULL,
  number_label VARCHAR(120) NULL,
  status VARCHAR(40) NOT NULL,
  tax DECIMAL(8,4) NULL,
  terms TEXT NULL,
  location VARCHAR(255) NULL,
  reference_text VARCHAR(500) NULL,
  custom_data JSON NULL,
  created_at DATETIME(6) NULL,
  source_sha256 CHAR(64) NOT NULL,
  INDEX idx_mboq_quote_org_status (organization_id, status),
  INDEX idx_mboq_quote_parent (parent_id),
  INDEX idx_mboq_quote_source (source_sha256)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mboq_quotation_lines (
  id VARCHAR(100) NOT NULL PRIMARY KEY,
  quotation_id VARCHAR(80) NOT NULL,
  item_id VARCHAR(100) NULL,
  ordinal INT NOT NULL DEFAULT 0,
  description TEXT NULL,
  specification TEXT NULL,
  unit VARCHAR(40) NULL,
  quantity DECIMAL(18,4) NULL,
  rate DECIMAL(18,4) NULL,
  conditions TEXT NULL,
  source_sha256 CHAR(64) NOT NULL,
  INDEX idx_mboq_quote_lines_quote (quotation_id, ordinal),
  INDEX idx_mboq_quote_lines_source (source_sha256)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
