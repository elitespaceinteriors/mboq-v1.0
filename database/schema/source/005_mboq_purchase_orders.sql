CREATE TABLE IF NOT EXISTS mboq_purchase_orders (
  id VARCHAR(100) NOT NULL PRIMARY KEY,
  organization_id VARCHAR(120) NOT NULL,
  quotation_id VARCHAR(80) NULL,
  po_number VARCHAR(120) NOT NULL,
  quote_number VARCHAR(120) NULL,
  client_name VARCHAR(255) NULL,
  project_name VARCHAR(255) NULL,
  status VARCHAR(40) NOT NULL DEFAULT 'issued',
  snapshot JSON NULL,
  created_at DATETIME(6) NULL,
  source_sha256 CHAR(64) NOT NULL,
  INDEX idx_mboq_po_org (organization_id, status),
  INDEX idx_mboq_po_quote (quotation_id),
  INDEX idx_mboq_po_source (source_sha256)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
