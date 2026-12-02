CREATE TABLE IF NOT EXISTS organizations (
  id CHAR(36) PRIMARY KEY,
  name VARCHAR(255) NOT NULL,
  status ENUM('active','suspended','archived') NOT NULL DEFAULT 'active',
  created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6)
);

CREATE TABLE IF NOT EXISTS departments (
  id CHAR(36) PRIMARY KEY,
  organization_id CHAR(36) NOT NULL,
  name VARCHAR(255) NOT NULL,
  status ENUM('active','archived') NOT NULL DEFAULT 'active',
  created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  UNIQUE KEY uq_department_org_name (organization_id, name),
  FOREIGN KEY (organization_id) REFERENCES organizations(id)
);

CREATE TABLE IF NOT EXISTS organization_memberships (
  user_id CHAR(36) NOT NULL,
  organization_id CHAR(36) NOT NULL,
  authority_role ENUM('Admin','Manager','Team') NOT NULL DEFAULT 'Team',
  status ENUM('active','suspended','revoked') NOT NULL DEFAULT 'active',
  created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (user_id, organization_id),
  FOREIGN KEY (user_id) REFERENCES app_users(id),
  FOREIGN KEY (organization_id) REFERENCES organizations(id)
);

CREATE TABLE IF NOT EXISTS membership_departments (
  user_id CHAR(36) NOT NULL,
  organization_id CHAR(36) NOT NULL,
  department_id CHAR(36) NOT NULL,
  PRIMARY KEY (user_id, organization_id, department_id),
  FOREIGN KEY (user_id, organization_id) REFERENCES organization_memberships(user_id, organization_id),
  FOREIGN KEY (department_id) REFERENCES departments(id)
);

CREATE TABLE IF NOT EXISTS applications (
  id CHAR(36) PRIMARY KEY,
  app_key VARCHAR(80) NOT NULL UNIQUE,
  name VARCHAR(255) NOT NULL,
  status ENUM('active','disabled') NOT NULL DEFAULT 'active'
);

CREATE TABLE IF NOT EXISTS features (
  id CHAR(36) PRIMARY KEY,
  application_id CHAR(36) NOT NULL,
  feature_key VARCHAR(120) NOT NULL UNIQUE,
  name VARCHAR(255) NOT NULL,
  status ENUM('active','disabled') NOT NULL DEFAULT 'active',
  FOREIGN KEY (application_id) REFERENCES applications(id)
);

CREATE TABLE IF NOT EXISTS feature_actions (
  feature_id CHAR(36) NOT NULL,
  action_key VARCHAR(80) NOT NULL,
  PRIMARY KEY (feature_id, action_key),
  FOREIGN KEY (feature_id) REFERENCES features(id)
);

CREATE TABLE IF NOT EXISTS permission_templates (
  id CHAR(36) PRIMARY KEY,
  organization_id CHAR(36) NULL,
  template_key VARCHAR(120) NOT NULL,
  name VARCHAR(255) NOT NULL,
  version INT NOT NULL DEFAULT 1,
  status ENUM('active','archived') NOT NULL DEFAULT 'active',
  UNIQUE KEY uq_template_scope (organization_id, template_key, version),
  FOREIGN KEY (organization_id) REFERENCES organizations(id)
);

CREATE TABLE IF NOT EXISTS template_grants (
  template_id CHAR(36) NOT NULL,
  feature_id CHAR(36) NOT NULL,
  action_key VARCHAR(80) NOT NULL,
  scope_definition JSON NOT NULL,
  PRIMARY KEY (template_id, feature_id, action_key),
  FOREIGN KEY (template_id) REFERENCES permission_templates(id),
  FOREIGN KEY (feature_id, action_key) REFERENCES feature_actions(feature_id, action_key)
);

CREATE TABLE IF NOT EXISTS user_template_assignments (
  user_id CHAR(36) NOT NULL,
  template_id CHAR(36) NOT NULL,
  organization_id CHAR(36) NOT NULL,
  assigned_by CHAR(36) NOT NULL,
  expires_at TIMESTAMP(6) NULL,
  reason VARCHAR(500) NOT NULL,
  created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (user_id, template_id, organization_id),
  FOREIGN KEY (user_id, organization_id) REFERENCES organization_memberships(user_id, organization_id),
  FOREIGN KEY (template_id) REFERENCES permission_templates(id),
  FOREIGN KEY (assigned_by) REFERENCES app_users(id)
);

CREATE TABLE IF NOT EXISTS permission_overrides (
  id CHAR(36) PRIMARY KEY,
  subject_user_id CHAR(36) NOT NULL,
  organization_id CHAR(36) NOT NULL,
  feature_id CHAR(36) NOT NULL,
  action_key VARCHAR(80) NOT NULL,
  effect ENUM('allow','deny') NOT NULL,
  scope_definition JSON NOT NULL,
  expires_at TIMESTAMP(6) NULL,
  granted_by CHAR(36) NOT NULL,
  reason VARCHAR(500) NOT NULL,
  created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  FOREIGN KEY (subject_user_id, organization_id) REFERENCES organization_memberships(user_id, organization_id),
  FOREIGN KEY (feature_id, action_key) REFERENCES feature_actions(feature_id, action_key),
  FOREIGN KEY (granted_by) REFERENCES app_users(id),
  INDEX idx_override_subject (subject_user_id, organization_id, expires_at)
);

CREATE TABLE IF NOT EXISTS delegation_limits (
  manager_user_id CHAR(36) NOT NULL,
  organization_id CHAR(36) NOT NULL,
  feature_id CHAR(36) NOT NULL,
  action_key VARCHAR(80) NOT NULL,
  scope_definition JSON NOT NULL,
  expires_at TIMESTAMP(6) NULL,
  granted_by CHAR(36) NOT NULL,
  PRIMARY KEY (manager_user_id, organization_id, feature_id, action_key),
  FOREIGN KEY (manager_user_id, organization_id) REFERENCES organization_memberships(user_id, organization_id),
  FOREIGN KEY (feature_id, action_key) REFERENCES feature_actions(feature_id, action_key),
  FOREIGN KEY (granted_by) REFERENCES app_users(id)
);

CREATE TABLE IF NOT EXISTS resource_assignments (
  resource_type VARCHAR(80) NOT NULL,
  resource_id CHAR(36) NOT NULL,
  user_id CHAR(36) NULL,
  department_id CHAR(36) NULL,
  organization_id CHAR(36) NOT NULL,
  created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  INDEX idx_resource_assignment (resource_type, resource_id, organization_id),
  FOREIGN KEY (user_id) REFERENCES app_users(id),
  FOREIGN KEY (department_id) REFERENCES departments(id),
  FOREIGN KEY (organization_id) REFERENCES organizations(id)
);

CREATE TABLE IF NOT EXISTS access_audit (
  id CHAR(36) PRIMARY KEY,
  actor_id CHAR(36) NULL,
  target_id CHAR(36) NULL,
  action VARCHAR(120) NOT NULL,
  old_value JSON NULL,
  new_value JSON NULL,
  request_id VARCHAR(120) NOT NULL,
  result ENUM('allowed','denied','conflict','error') NOT NULL,
  created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  FOREIGN KEY (actor_id) REFERENCES app_users(id),
  FOREIGN KEY (target_id) REFERENCES app_users(id),
  INDEX idx_access_audit_time (created_at),
  INDEX idx_access_audit_target (target_id, created_at)
);
