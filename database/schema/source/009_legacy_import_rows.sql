CREATE TABLE IF NOT EXISTS legacy_import_rows (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  source_name VARCHAR(255) NOT NULL,
  source_sha256 CHAR(64) NOT NULL,
  legacy_table_name VARCHAR(255) NOT NULL,
  row_index INT UNSIGNED NOT NULL,
  payload JSON NOT NULL,
  imported_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  UNIQUE KEY legacy_import_row_key (source_sha256, legacy_table_name, row_index),
  KEY legacy_import_source_key (source_sha256, legacy_table_name)
);
