CREATE TABLE IF NOT EXISTS zen_cart_mcp_tokens (
  token_id int(11) NOT NULL AUTO_INCREMENT,
  token_hash char(64) NOT NULL,
  token_prefix varchar(24) NOT NULL,
  scope enum('chatbot','readonly','operator','admin') NOT NULL DEFAULT 'readonly',
  label varchar(128) DEFAULT NULL,
  created_by varchar(64) DEFAULT NULL,
  created_at datetime NOT NULL,
  revoked_at datetime DEFAULT NULL,
  expires_at datetime DEFAULT NULL,
  PRIMARY KEY (token_id),
  UNIQUE KEY idx_token_hash (token_hash),
  KEY idx_token_prefix (token_prefix),
  KEY idx_revoked (revoked_at)
);

CREATE TABLE IF NOT EXISTS zen_cart_mcp_audit (
  audit_id bigint(20) NOT NULL AUTO_INCREMENT,
  token_prefix varchar(24) DEFAULT NULL,
  tool_name varchar(128) NOT NULL,
  args_hash char(64) NOT NULL,
  result_status varchar(32) NOT NULL,
  result_summary varchar(512) DEFAULT NULL,
  client_ip varchar(45) DEFAULT NULL,
  dry_run tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY (audit_id),
  KEY idx_tool_created (tool_name, created_at),
  KEY idx_token_created (token_prefix, created_at)
);

CREATE TABLE IF NOT EXISTS zen_cart_mcp_confirm_tokens (
  confirm_id int(11) NOT NULL AUTO_INCREMENT,
  confirm_token char(64) NOT NULL,
  payload_hash char(64) NOT NULL,
  tool_name varchar(128) NOT NULL,
  token_prefix varchar(24) NOT NULL,
  expires_at datetime NOT NULL,
  used_at datetime DEFAULT NULL,
  PRIMARY KEY (confirm_id),
  UNIQUE KEY idx_confirm_token (confirm_token),
  KEY idx_expires (expires_at)
);

CREATE TABLE IF NOT EXISTS zen_cart_mcp_idempotency (
  idempotency_id bigint(20) NOT NULL AUTO_INCREMENT,
  idempotency_key varchar(128) NOT NULL,
  token_prefix varchar(24) NOT NULL,
  tool_name varchar(128) NOT NULL,
  response_json mediumtext NOT NULL,
  created_at datetime NOT NULL,
  expires_at datetime NOT NULL,
  PRIMARY KEY (idempotency_id),
  UNIQUE KEY idx_idempotency (idempotency_key, token_prefix, tool_name),
  KEY idx_expires (expires_at)
);

CREATE TABLE IF NOT EXISTS zen_cart_mcp_customer_notes (
  note_id int(11) NOT NULL AUTO_INCREMENT,
  customers_id int(11) NOT NULL,
  note_text text NOT NULL,
  created_by varchar(64) DEFAULT NULL,
  token_prefix varchar(24) DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY (note_id),
  KEY idx_customers (customers_id)
);

CREATE TABLE IF NOT EXISTS zen_cart_mcp_rate_limit (
  rate_id bigint(20) NOT NULL AUTO_INCREMENT,
  bucket_key varchar(128) NOT NULL,
  window_start int(11) NOT NULL,
  hit_count int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (rate_id),
  UNIQUE KEY idx_bucket_window (bucket_key, window_start)
);

CREATE TABLE IF NOT EXISTS zen_cart_mcp_shipping_upgrades (
  upgrade_id int(11) NOT NULL AUTO_INCREMENT,
  source_orders_id int(11) NOT NULL,
  customers_id int(11) NOT NULL,
  products_id int(11) NOT NULL,
  from_module varchar(64) NOT NULL DEFAULT '',
  from_title varchar(255) NOT NULL DEFAULT '',
  from_cost decimal(15,4) NOT NULL DEFAULT 0.0000,
  to_module varchar(64) NOT NULL,
  to_title varchar(255) NOT NULL,
  to_cost decimal(15,4) NOT NULL DEFAULT 0.0000,
  delta_amount decimal(15,4) NOT NULL DEFAULT 0.0000,
  fee_orders_id int(11) DEFAULT NULL,
  status enum('pending','applied','cancelled','expired') NOT NULL DEFAULT 'pending',
  kind varchar(32) NOT NULL DEFAULT 'shipping_upgrade',
  pending_json mediumtext DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  expires_at datetime DEFAULT NULL,
  PRIMARY KEY (upgrade_id),
  KEY idx_source_status (source_orders_id, status),
  KEY idx_source_kind (source_orders_id, kind, status),
  KEY idx_products_id (products_id),
  KEY idx_fee_orders (fee_orders_id),
  KEY idx_expires (expires_at, status)
);

CREATE TABLE IF NOT EXISTS zen_cart_mcp_cs_requests (
  request_id int(11) NOT NULL AUTO_INCREMENT,
  orders_id int(11) NOT NULL DEFAULT 0,
  customers_id int(11) NOT NULL DEFAULT 0,
  request_type varchar(64) NOT NULL,
  status enum('queued','in_progress','done','cancelled') NOT NULL DEFAULT 'queued',
  customer_summary text NOT NULL,
  admin_notes text,
  payload_json mediumtext DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (request_id),
  KEY idx_status_created (status, created_at),
  KEY idx_orders (orders_id),
  KEY idx_customers (customers_id)
);
