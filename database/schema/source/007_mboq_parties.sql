CREATE TABLE IF NOT EXISTS mboq_clients (
  id VARCHAR(100) NOT NULL PRIMARY KEY,
  organization_id VARCHAR(120) NOT NULL,
  name VARCHAR(255) NOT NULL,
  name_key VARCHAR(255) NULL,
  created_at DATETIME(6) NULL,
  source_sha256 CHAR(64) NOT NULL,
  INDEX idx_mboq_client_org (organization_id, name),
  INDEX idx_mboq_client_source (source_sha256)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mboq_suppliers (
  id VARCHAR(100) NOT NULL PRIMARY KEY,
  organization_id VARCHAR(120) NOT NULL,
  name VARCHAR(255) NOT NULL,
  email VARCHAR(320) NULL,
  phone VARCHAR(64) NULL,
  status VARCHAR(40) NOT NULL DEFAULT 'active',
  created_at DATETIME(6) NULL,
  source_sha256 CHAR(64) NOT NULL,
  INDEX idx_mboq_supplier_org (organization_id, name),
  INDEX idx_mboq_supplier_source (source_sha256)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
