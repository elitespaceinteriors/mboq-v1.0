-- Read-only operational audit projection. Source history remains preserved in legacy_import_rows.
CREATE TABLE IF NOT EXISTS mboq_audit_events (
  id VARCHAR(180) NOT NULL PRIMARY KEY,
  organization_id VARCHAR(120) NOT NULL,
  event_type VARCHAR(80) NOT NULL,
  entity_id VARCHAR(180) NULL,
  action VARCHAR(180) NOT NULL,
  actor VARCHAR(255) NULL,
  summary JSON NULL,
  occurred_at DATETIME(6) NULL,
  source_sha256 CHAR(64) NOT NULL,
  KEY idx_mboq_audit_org_time (organization_id, occurred_at),
  KEY idx_mboq_audit_type (event_type),
  KEY idx_mboq_audit_source (source_sha256)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
