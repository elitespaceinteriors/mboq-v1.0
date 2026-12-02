CREATE TABLE IF NOT EXISTS mboq_purchase_order_actions (
  id CHAR(36) NOT NULL PRIMARY KEY,
  purchase_order_id VARCHAR(100) NOT NULL,
  action VARCHAR(40) NOT NULL,
  actor_subject VARCHAR(255) NOT NULL,
  actor_name VARCHAR(255) NULL,
  reason TEXT NULL,
  payload JSON NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  source_sha256 CHAR(64) NOT NULL,
  INDEX idx_mboq_po_action_order (purchase_order_id, created_at),
  INDEX idx_mboq_po_action_source (source_sha256)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
