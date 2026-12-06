-- Clinic schema, engine: sqlite. Generated; statements end with ";" at end of line.
-- Money is integer minor units (cents). Timestamps are UTC.
CREATE TABLE clinics (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  slug VARCHAR(50) NOT NULL,
  name VARCHAR(150) NOT NULL,
  legal_name VARCHAR(150),
  address TEXT,
  phone VARCHAR(30),
  tax_no VARCHAR(50),
  currency VARCHAR(3) NOT NULL DEFAULT 'EGP',
  locale VARCHAR(10) NOT NULL DEFAULT 'ar-EG',
  timezone VARCHAR(64) NOT NULL DEFAULT 'Africa/Cairo',
  logo_path VARCHAR(255),
  status VARCHAR(10) NOT NULL DEFAULT 'active' CHECK (status IN ('active','suspended')),
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  CONSTRAINT uq_clinics_slug UNIQUE (slug),
  CONSTRAINT ck_clinics_1 CHECK (slug = LOWER(slug))
);
CREATE TABLE users (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  username VARCHAR(64) NOT NULL,
  display_name VARCHAR(100) NOT NULL,
  email VARCHAR(255),
  password_hash VARCHAR(255) NOT NULL,
  active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  last_login_at TEXT CHECK (last_login_at IS NULL OR COALESCE(datetime(last_login_at) = last_login_at, 0)),
  failed_count INTEGER NOT NULL DEFAULT 0 CHECK (failed_count >= 0),
  locked_until TEXT CHECK (locked_until IS NULL OR COALESCE(datetime(locked_until) = locked_until, 0)),
  password_changed_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (password_changed_at IS NULL OR COALESCE(datetime(password_changed_at) = password_changed_at, 0)),
  must_change_password INTEGER NOT NULL DEFAULT 0 CHECK (must_change_password IN (0,1)),
  theme VARCHAR(10) NOT NULL DEFAULT 'light' CHECK (theme IN ('light','dark','system')),
  totp_secret_enc TEXT,
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  created_by INTEGER,
  deleted_at TEXT CHECK (deleted_at IS NULL OR COALESCE(datetime(deleted_at) = deleted_at, 0)),
  CONSTRAINT uq_users_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_users_clinic_id_username UNIQUE (clinic_id, username),
  CONSTRAINT uq_users_clinic_id_email UNIQUE (clinic_id, email),
  CONSTRAINT ck_users_1 CHECK (username = LOWER(username)),
  CONSTRAINT fk_users_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_users_clinic_id_created_by ON users (clinic_id, created_by);
CREATE TABLE settings (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  setting_key VARCHAR(100) NOT NULL,
  setting_value TEXT,
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  created_by INTEGER,
  CONSTRAINT uq_settings_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_settings_clinic_id_setting_key UNIQUE (clinic_id, setting_key),
  CONSTRAINT fk_settings_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_settings_clinic_id_created_by ON settings (clinic_id, created_by);
CREATE TABLE roles (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  code VARCHAR(40) NOT NULL,
  name_en VARCHAR(100) NOT NULL,
  name_ar VARCHAR(100) NOT NULL,
  is_system INTEGER NOT NULL DEFAULT 1 CHECK (is_system IN (0,1)),
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  created_by INTEGER,
  CONSTRAINT uq_roles_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_roles_clinic_id_code UNIQUE (clinic_id, code),
  CONSTRAINT fk_roles_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_roles_clinic_id_created_by ON roles (clinic_id, created_by);
CREATE TABLE permissions (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  code VARCHAR(60) NOT NULL,
  description_en VARCHAR(255) NOT NULL,
  description_ar VARCHAR(255) NOT NULL,
  CONSTRAINT uq_permissions_code UNIQUE (code)
);
CREATE TABLE role_permissions (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  role_id INTEGER NOT NULL,
  permission_id INTEGER NOT NULL,
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  CONSTRAINT uq_role_permissions_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_role_permissions_role_id_permission_id UNIQUE (role_id, permission_id),
  CONSTRAINT fk_role_permissions_role_id FOREIGN KEY (clinic_id, role_id) REFERENCES roles (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_role_permissions_permission_id FOREIGN KEY (permission_id) REFERENCES permissions (id) ON DELETE RESTRICT
);
CREATE INDEX ix_role_permissions_clinic_id_role_id ON role_permissions (clinic_id, role_id);
CREATE INDEX ix_role_permissions_permission_id ON role_permissions (permission_id);
CREATE TABLE user_roles (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  user_id INTEGER NOT NULL,
  role_id INTEGER NOT NULL,
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  CONSTRAINT uq_user_roles_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_user_roles_user_id_role_id UNIQUE (user_id, role_id),
  CONSTRAINT fk_user_roles_user_id FOREIGN KEY (clinic_id, user_id) REFERENCES users (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_user_roles_role_id FOREIGN KEY (clinic_id, role_id) REFERENCES roles (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_user_roles_clinic_id_user_id ON user_roles (clinic_id, user_id);
CREATE INDEX ix_user_roles_clinic_id_role_id ON user_roles (clinic_id, role_id);
CREATE TABLE login_attempts (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  username VARCHAR(64) NOT NULL,
  ip VARCHAR(45),
  success INTEGER NOT NULL DEFAULT 0 CHECK (success IN (0,1)),
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  created_by INTEGER,
  CONSTRAINT uq_login_attempts_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_login_attempts_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_login_attempts_clinic_id_username_created_at ON login_attempts (clinic_id, username, created_at);
CREATE INDEX ix_login_attempts_ip_created_at ON login_attempts (ip, created_at);
CREATE INDEX ix_login_attempts_clinic_id_created_by ON login_attempts (clinic_id, created_by);
CREATE TABLE password_resets (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  user_id INTEGER NOT NULL,
  token_hash VARCHAR(64) NOT NULL,
  expires_at TEXT NOT NULL CHECK (expires_at IS NULL OR COALESCE(datetime(expires_at) = expires_at, 0)),
  used_at TEXT CHECK (used_at IS NULL OR COALESCE(datetime(used_at) = used_at, 0)),
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  created_by INTEGER,
  CONSTRAINT uq_password_resets_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_password_resets_token_hash UNIQUE (token_hash),
  CONSTRAINT fk_password_resets_user_id FOREIGN KEY (clinic_id, user_id) REFERENCES users (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_password_resets_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_password_resets_clinic_id_user_id ON password_resets (clinic_id, user_id);
CREATE INDEX ix_password_resets_clinic_id_created_by ON password_resets (clinic_id, created_by);
CREATE TABLE audit_log (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  user_id INTEGER,
  action VARCHAR(60) NOT NULL,
  entity VARCHAR(40),
  entity_id INTEGER,
  ip VARCHAR(45),
  details TEXT,
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  created_by INTEGER,
  CONSTRAINT uq_audit_log_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_audit_log_user_id FOREIGN KEY (clinic_id, user_id) REFERENCES users (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_audit_log_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_audit_log_clinic_id_entity_entity_id ON audit_log (clinic_id, entity, entity_id);
CREATE INDEX ix_audit_log_clinic_id_created_at ON audit_log (clinic_id, created_at);
CREATE INDEX ix_audit_log_clinic_id_user_id ON audit_log (clinic_id, user_id);
CREATE INDEX ix_audit_log_clinic_id_created_by ON audit_log (clinic_id, created_by);
CREATE TABLE species (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  code VARCHAR(40) NOT NULL,
  name_ar VARCHAR(100) NOT NULL,
  name_en VARCHAR(100) NOT NULL,
  sort_order INTEGER NOT NULL DEFAULT 0,
  active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  created_by INTEGER,
  CONSTRAINT uq_species_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_species_clinic_id_code UNIQUE (clinic_id, code),
  CONSTRAINT fk_species_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_species_clinic_id_created_by ON species (clinic_id, created_by);
CREATE TABLE coat_types (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  code VARCHAR(40) NOT NULL,
  name_ar VARCHAR(100) NOT NULL,
  name_en VARCHAR(100) NOT NULL,
  sort_order INTEGER NOT NULL DEFAULT 0,
  active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  created_by INTEGER,
  CONSTRAINT uq_coat_types_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_coat_types_clinic_id_code UNIQUE (clinic_id, code),
  CONSTRAINT fk_coat_types_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_coat_types_clinic_id_created_by ON coat_types (clinic_id, created_by);
CREATE TABLE microchip_registries (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  code VARCHAR(40) NOT NULL,
  name_ar VARCHAR(100) NOT NULL,
  name_en VARCHAR(100) NOT NULL,
  sort_order INTEGER NOT NULL DEFAULT 0,
  active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  created_by INTEGER,
  CONSTRAINT uq_microchip_registries_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_microchip_registries_clinic_id_code UNIQUE (clinic_id, code),
  CONSTRAINT fk_microchip_registries_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_microchip_registries_clinic_id_created_by ON microchip_registries (clinic_id, created_by);
CREATE TABLE body_systems (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  code VARCHAR(40) NOT NULL,
  name_ar VARCHAR(100) NOT NULL,
  name_en VARCHAR(100) NOT NULL,
  sort_order INTEGER NOT NULL DEFAULT 0,
  active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  created_by INTEGER,
  CONSTRAINT uq_body_systems_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_body_systems_clinic_id_code UNIQUE (clinic_id, code),
  CONSTRAINT fk_body_systems_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_body_systems_clinic_id_created_by ON body_systems (clinic_id, created_by);
CREATE TABLE product_categories (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  code VARCHAR(40) NOT NULL,
  name_ar VARCHAR(100) NOT NULL,
  name_en VARCHAR(100) NOT NULL,
  sort_order INTEGER NOT NULL DEFAULT 0,
  active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  created_by INTEGER,
  CONSTRAINT uq_product_categories_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_product_categories_clinic_id_code UNIQUE (clinic_id, code),
  CONSTRAINT fk_product_categories_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_product_categories_clinic_id_created_by ON product_categories (clinic_id, created_by);
CREATE TABLE breeds (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  species_id INTEGER NOT NULL,
  name_ar VARCHAR(100) NOT NULL,
  name_en VARCHAR(100) NOT NULL,
  active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  created_by INTEGER,
  CONSTRAINT uq_breeds_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_breeds_clinic_id_species_id_name_en UNIQUE (clinic_id, species_id, name_en),
  CONSTRAINT fk_breeds_species_id FOREIGN KEY (clinic_id, species_id) REFERENCES species (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_breeds_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_breeds_clinic_id_created_by ON breeds (clinic_id, created_by);
CREATE TABLE owners (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  full_name VARCHAR(255) NOT NULL,
  phone_mobile VARCHAR(20) NOT NULL,
  phone_alt VARCHAR(20),
  email VARCHAR(255),
  address TEXT,
  notes TEXT,
  status VARCHAR(10) NOT NULL DEFAULT 'active' CHECK (status IN ('active','inactive')),
  registered_on TEXT NOT NULL DEFAULT (date('now')) CHECK (registered_on IS NULL OR COALESCE(date(registered_on) = registered_on, 0)),
  legacy_code VARCHAR(17),
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  created_by INTEGER,
  deleted_at TEXT CHECK (deleted_at IS NULL OR COALESCE(datetime(deleted_at) = deleted_at, 0)),
  CONSTRAINT uq_owners_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_owners_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_owners_clinic_id_phone_mobile ON owners (clinic_id, phone_mobile);
CREATE INDEX ix_owners_clinic_id_full_name ON owners (clinic_id, full_name);
CREATE INDEX ix_owners_clinic_id_status ON owners (clinic_id, status);
CREATE INDEX ix_owners_clinic_id_created_by ON owners (clinic_id, created_by);
CREATE TABLE patients (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  owner_id INTEGER NOT NULL,
  name VARCHAR(100) NOT NULL,
  species_id INTEGER NOT NULL,
  breed_id INTEGER,
  breed_text VARCHAR(100),
  sex VARCHAR(10) NOT NULL DEFAULT 'unknown' CHECK (sex IN ('male','female','unknown')),
  color VARCHAR(60),
  coat_type_id INTEGER,
  birth_date TEXT CHECK (birth_date IS NULL OR COALESCE(date(birth_date) = birth_date, 0)),
  birth_date_approx INTEGER NOT NULL DEFAULT 0 CHECK (birth_date_approx IN (0,1)),
  microchip_no VARCHAR(20),
  microchip_registry_id INTEGER,
  temperament VARCHAR(100),
  neutered INTEGER NOT NULL DEFAULT 0 CHECK (neutered IN (0,1)),
  deceased_on TEXT CHECK (deceased_on IS NULL OR COALESCE(date(deceased_on) = deceased_on, 0)),
  notes TEXT,
  legacy_code VARCHAR(17),
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  created_by INTEGER,
  deleted_at TEXT CHECK (deleted_at IS NULL OR COALESCE(datetime(deleted_at) = deleted_at, 0)),
  CONSTRAINT uq_patients_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_patients_clinic_id_microchip_no UNIQUE (clinic_id, microchip_no),
  CONSTRAINT fk_patients_owner_id FOREIGN KEY (clinic_id, owner_id) REFERENCES owners (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_patients_species_id FOREIGN KEY (clinic_id, species_id) REFERENCES species (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_patients_breed_id FOREIGN KEY (clinic_id, breed_id) REFERENCES breeds (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_patients_coat_type_id FOREIGN KEY (clinic_id, coat_type_id) REFERENCES coat_types (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_patients_microchip_registry_id FOREIGN KEY (clinic_id, microchip_registry_id) REFERENCES microchip_registries (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_patients_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_patients_clinic_id_name ON patients (clinic_id, name);
CREATE INDEX ix_patients_clinic_id_owner_id ON patients (clinic_id, owner_id);
CREATE INDEX ix_patients_clinic_id_species_id ON patients (clinic_id, species_id);
CREATE INDEX ix_patients_clinic_id_breed_id ON patients (clinic_id, breed_id);
CREATE INDEX ix_patients_clinic_id_coat_type_id ON patients (clinic_id, coat_type_id);
CREATE INDEX ix_patients_clinic_id_microchip_registry_id ON patients (clinic_id, microchip_registry_id);
CREATE INDEX ix_patients_clinic_id_created_by ON patients (clinic_id, created_by);
CREATE TABLE visits (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  patient_id INTEGER NOT NULL,
  vet_user_id INTEGER,
  visit_at TEXT NOT NULL CHECK (visit_at IS NULL OR COALESCE(datetime(visit_at) = visit_at, 0)),
  weight_g INTEGER CHECK (weight_g IS NULL OR weight_g > 0),
  symptoms_enc TEXT,
  diagnosis_enc TEXT,
  treatment_enc TEXT,
  notes_enc TEXT,
  temp_c NUMERIC(4,1),
  heart_rate INTEGER,
  resp_rate INTEGER,
  mucous VARCHAR(20),
  crt VARCHAR(10),
  hydration VARCHAR(20),
  bcs SMALLINT,
  pain SMALLINT,
  extras_enc TEXT,
  follow_up_appointment_id INTEGER,
  exam_enc TEXT,
  follow_up_on DATE,
  appointment_id INTEGER,
  key_version INTEGER NOT NULL DEFAULT 1,
  status VARCHAR(10) NOT NULL DEFAULT 'open' CHECK (status IN ('open','closed')),
  closed_at TEXT CHECK (closed_at IS NULL OR COALESCE(datetime(closed_at) = closed_at, 0)),
  legacy_code VARCHAR(17),
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  created_by INTEGER,
  CONSTRAINT uq_visits_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_visits_appointment_id FOREIGN KEY (clinic_id, appointment_id) REFERENCES appointments (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_visits_patient_id FOREIGN KEY (clinic_id, patient_id) REFERENCES patients (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_visits_vet_user_id FOREIGN KEY (clinic_id, vet_user_id) REFERENCES users (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_visits_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_visits_clinic_id_patient_id_visit_at ON visits (clinic_id, patient_id, visit_at);
CREATE INDEX ix_visits_clinic_id_visit_at ON visits (clinic_id, visit_at);
CREATE INDEX ix_visits_clinic_id_vet_user_id ON visits (clinic_id, vet_user_id);
CREATE INDEX ix_visits_clinic_id_appointment_id ON visits (clinic_id, appointment_id);
CREATE INDEX ix_visits_clinic_id_follow_up_appointment_id ON visits (clinic_id, follow_up_appointment_id);
CREATE INDEX ix_visits_clinic_id_created_by ON visits (clinic_id, created_by);
CREATE TABLE visit_systems (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  visit_id INTEGER NOT NULL,
  body_system_id INTEGER NOT NULL,
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  CONSTRAINT uq_visit_systems_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_visit_systems_visit_id_body_system_id UNIQUE (visit_id, body_system_id),
  CONSTRAINT fk_visit_systems_visit_id FOREIGN KEY (clinic_id, visit_id) REFERENCES visits (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_visit_systems_body_system_id FOREIGN KEY (clinic_id, body_system_id) REFERENCES body_systems (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_visit_systems_clinic_id_visit_id ON visit_systems (clinic_id, visit_id);
CREATE INDEX ix_visit_systems_clinic_id_body_system_id ON visit_systems (clinic_id, body_system_id);
CREATE TABLE visit_addenda (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  visit_id INTEGER NOT NULL,
  note_enc TEXT NOT NULL,
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  created_by INTEGER,
  CONSTRAINT uq_visit_addenda_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_visit_addenda_visit_id FOREIGN KEY (clinic_id, visit_id) REFERENCES visits (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_visit_addenda_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_visit_addenda_clinic_id_visit_id ON visit_addenda (clinic_id, visit_id);
CREATE INDEX ix_visit_addenda_clinic_id_created_by ON visit_addenda (clinic_id, created_by);
CREATE TABLE suppliers (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  name VARCHAR(150) NOT NULL,
  phone VARCHAR(20),
  email VARCHAR(255),
  address VARCHAR(255),
  notes TEXT,
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  created_by INTEGER,
  deleted_at TEXT CHECK (deleted_at IS NULL OR COALESCE(datetime(deleted_at) = deleted_at, 0)),
  CONSTRAINT uq_suppliers_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_suppliers_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_suppliers_clinic_id_created_by ON suppliers (clinic_id, created_by);
CREATE TABLE products (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  sku VARCHAR(40) NOT NULL,
  name VARCHAR(255) NOT NULL,
  category_id INTEGER,
  default_supplier_id INTEGER,
  unit VARCHAR(20) NOT NULL DEFAULT 'unit',
  sell_price_cents INTEGER NOT NULL DEFAULT 0 CHECK (sell_price_cents >= 0),
  reorder_level INTEGER NOT NULL DEFAULT 0 CHECK (reorder_level >= 0),
  is_drug INTEGER NOT NULL DEFAULT 0 CHECK (is_drug IN (0,1)),
  active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  created_by INTEGER,
  deleted_at TEXT CHECK (deleted_at IS NULL OR COALESCE(datetime(deleted_at) = deleted_at, 0)),
  CONSTRAINT uq_products_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_products_clinic_id_sku UNIQUE (clinic_id, sku),
  CONSTRAINT fk_products_category_id FOREIGN KEY (clinic_id, category_id) REFERENCES product_categories (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_products_default_supplier_id FOREIGN KEY (clinic_id, default_supplier_id) REFERENCES suppliers (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_products_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_products_clinic_id_name ON products (clinic_id, name);
CREATE INDEX ix_products_clinic_id_category_id ON products (clinic_id, category_id);
CREATE INDEX ix_products_clinic_id_default_supplier_id ON products (clinic_id, default_supplier_id);
CREATE INDEX ix_products_clinic_id_created_by ON products (clinic_id, created_by);
CREATE TABLE stock_batches (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  product_id INTEGER NOT NULL,
  supplier_id INTEGER,
  batch_no VARCHAR(60),
  received_on TEXT NOT NULL DEFAULT (date('now')) CHECK (received_on IS NULL OR COALESCE(date(received_on) = received_on, 0)),
  expires_on TEXT CHECK (expires_on IS NULL OR COALESCE(date(expires_on) = expires_on, 0)),
  qty_received INTEGER NOT NULL CHECK (qty_received > 0),
  cost_cents INTEGER NOT NULL DEFAULT 0 CHECK (cost_cents >= 0),
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  created_by INTEGER,
  CONSTRAINT uq_stock_batches_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_stock_batches_product_id FOREIGN KEY (clinic_id, product_id) REFERENCES products (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_stock_batches_supplier_id FOREIGN KEY (clinic_id, supplier_id) REFERENCES suppliers (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_stock_batches_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_stock_batches_clinic_id_expires_on ON stock_batches (clinic_id, expires_on);
CREATE INDEX ix_stock_batches_clinic_id_product_id ON stock_batches (clinic_id, product_id);
CREATE INDEX ix_stock_batches_clinic_id_supplier_id ON stock_batches (clinic_id, supplier_id);
CREATE INDEX ix_stock_batches_clinic_id_created_by ON stock_batches (clinic_id, created_by);
CREATE TABLE visit_medications (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  visit_id INTEGER NOT NULL,
  product_id INTEGER,
  drug_name VARCHAR(255) NOT NULL,
  batch_id INTEGER,
  qty INTEGER NOT NULL DEFAULT 1 CHECK (qty > 0),
  dose VARCHAR(100),
  frequency VARCHAR(100),
  duration VARCHAR(100),
  instructions TEXT,
  route VARCHAR(20),
  injected_in_clinic INTEGER NOT NULL DEFAULT 0,
  sort_order INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  created_by INTEGER,
  CONSTRAINT uq_visit_medications_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_visit_medications_visit_id FOREIGN KEY (clinic_id, visit_id) REFERENCES visits (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_visit_medications_product_id FOREIGN KEY (clinic_id, product_id) REFERENCES products (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_visit_medications_batch_id FOREIGN KEY (clinic_id, batch_id) REFERENCES stock_batches (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_visit_medications_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_visit_medications_clinic_id_visit_id ON visit_medications (clinic_id, visit_id);
CREATE INDEX ix_visit_medications_clinic_id_product_id ON visit_medications (clinic_id, product_id);
CREATE INDEX ix_visit_medications_clinic_id_batch_id ON visit_medications (clinic_id, batch_id);
CREATE INDEX ix_visit_medications_clinic_id_created_by ON visit_medications (clinic_id, created_by);
CREATE TABLE invoices (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  number INTEGER CHECK (number IS NULL OR number > 0),
  owner_id INTEGER NOT NULL,
  visit_id INTEGER,
  status VARCHAR(10) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','issued','paid','void')),
  subtotal_cents INTEGER NOT NULL DEFAULT 0 CHECK (subtotal_cents >= 0),
  discount_cents INTEGER NOT NULL DEFAULT 0 CHECK (discount_cents >= 0),
  tax_cents INTEGER NOT NULL DEFAULT 0 CHECK (tax_cents >= 0),
  total_cents INTEGER NOT NULL DEFAULT 0 CHECK (total_cents >= 0),
  issued_at TEXT CHECK (issued_at IS NULL OR COALESCE(datetime(issued_at) = issued_at, 0)),
  voided_at TEXT CHECK (voided_at IS NULL OR COALESCE(datetime(voided_at) = voided_at, 0)),
  void_reason TEXT,
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  created_by INTEGER,
  CONSTRAINT uq_invoices_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_invoices_clinic_id_number UNIQUE (clinic_id, number),
  CONSTRAINT ck_invoices_1 CHECK (total_cents = subtotal_cents - discount_cents + tax_cents),
  CONSTRAINT ck_invoices_2 CHECK (status <> 'void' OR void_reason IS NOT NULL),
  CONSTRAINT ck_invoices_3 CHECK (status = 'draft' OR number IS NOT NULL),
  CONSTRAINT fk_invoices_owner_id FOREIGN KEY (clinic_id, owner_id) REFERENCES owners (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_invoices_visit_id FOREIGN KEY (clinic_id, visit_id) REFERENCES visits (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_invoices_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_invoices_clinic_id_status_issued_at ON invoices (clinic_id, status, issued_at);
CREATE INDEX ix_invoices_clinic_id_owner_id ON invoices (clinic_id, owner_id);
CREATE INDEX ix_invoices_clinic_id_visit_id ON invoices (clinic_id, visit_id);
CREATE INDEX ix_invoices_clinic_id_created_by ON invoices (clinic_id, created_by);
CREATE TABLE invoice_items (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  invoice_id INTEGER NOT NULL,
  product_id INTEGER,
  description VARCHAR(255) NOT NULL,
  qty INTEGER NOT NULL DEFAULT 1 CHECK (qty > 0),
  unit_price_cents INTEGER NOT NULL CHECK (unit_price_cents >= 0),
  line_total_cents INTEGER NOT NULL CHECK (line_total_cents >= 0),
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  created_by INTEGER,
  CONSTRAINT uq_invoice_items_tenant UNIQUE (clinic_id, id),
  CONSTRAINT ck_invoice_items_1 CHECK (line_total_cents = qty * unit_price_cents),
  CONSTRAINT fk_invoice_items_invoice_id FOREIGN KEY (clinic_id, invoice_id) REFERENCES invoices (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_invoice_items_product_id FOREIGN KEY (clinic_id, product_id) REFERENCES products (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_invoice_items_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_invoice_items_clinic_id_invoice_id ON invoice_items (clinic_id, invoice_id);
CREATE INDEX ix_invoice_items_clinic_id_product_id ON invoice_items (clinic_id, product_id);
CREATE INDEX ix_invoice_items_clinic_id_created_by ON invoice_items (clinic_id, created_by);
CREATE TABLE payments (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  invoice_id INTEGER NOT NULL,
  amount_cents INTEGER NOT NULL CHECK (amount_cents > 0),
  method VARCHAR(10) NOT NULL CHECK (method IN ('cash','card','transfer')),
  paid_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (paid_at IS NULL OR COALESCE(datetime(paid_at) = paid_at, 0)),
  note VARCHAR(255),
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  created_by INTEGER,
  CONSTRAINT uq_payments_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_payments_invoice_id FOREIGN KEY (clinic_id, invoice_id) REFERENCES invoices (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_payments_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_payments_clinic_id_invoice_id ON payments (clinic_id, invoice_id);
CREATE INDEX ix_payments_clinic_id_created_by ON payments (clinic_id, created_by);
CREATE TABLE stock_movements (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  product_id INTEGER NOT NULL,
  batch_id INTEGER,
  qty_delta INTEGER NOT NULL CHECK (qty_delta <> 0),
  reason VARCHAR(10) NOT NULL CHECK (reason IN ('receive','dispense','adjust','expire','return')),
  visit_id INTEGER,
  invoice_id INTEGER,
  note VARCHAR(255),
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  created_by INTEGER,
  CONSTRAINT uq_stock_movements_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_stock_movements_product_id FOREIGN KEY (clinic_id, product_id) REFERENCES products (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_stock_movements_batch_id FOREIGN KEY (clinic_id, batch_id) REFERENCES stock_batches (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_stock_movements_visit_id FOREIGN KEY (clinic_id, visit_id) REFERENCES visits (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_stock_movements_invoice_id FOREIGN KEY (clinic_id, invoice_id) REFERENCES invoices (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_stock_movements_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_stock_movements_clinic_id_product_id_created_at ON stock_movements (clinic_id, product_id, created_at);
CREATE INDEX ix_stock_movements_clinic_id_batch_id ON stock_movements (clinic_id, batch_id);
CREATE INDEX ix_stock_movements_clinic_id_visit_id ON stock_movements (clinic_id, visit_id);
CREATE INDEX ix_stock_movements_clinic_id_invoice_id ON stock_movements (clinic_id, invoice_id);
CREATE INDEX ix_stock_movements_clinic_id_created_by ON stock_movements (clinic_id, created_by);
CREATE TABLE appointments (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  owner_id INTEGER NOT NULL,
  patient_id INTEGER,
  vet_user_id INTEGER,
  starts_at TEXT NOT NULL CHECK (starts_at IS NULL OR COALESCE(datetime(starts_at) = starts_at, 0)),
  duration_min INTEGER NOT NULL DEFAULT 30 CHECK (duration_min > 0),
  reason VARCHAR(255),
  status VARCHAR(10) NOT NULL DEFAULT 'booked' CHECK (status IN ('booked','arrived','done','cancelled','no_show')),
  reminder_sent_at TEXT CHECK (reminder_sent_at IS NULL OR COALESCE(datetime(reminder_sent_at) = reminder_sent_at, 0)),
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  created_by INTEGER,
  CONSTRAINT uq_appointments_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_appointments_owner_id FOREIGN KEY (clinic_id, owner_id) REFERENCES owners (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_appointments_patient_id FOREIGN KEY (clinic_id, patient_id) REFERENCES patients (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_appointments_vet_user_id FOREIGN KEY (clinic_id, vet_user_id) REFERENCES users (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_appointments_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_appointments_clinic_id_starts_at ON appointments (clinic_id, starts_at);
CREATE INDEX ix_appointments_clinic_id_owner_id ON appointments (clinic_id, owner_id);
CREATE INDEX ix_appointments_clinic_id_patient_id ON appointments (clinic_id, patient_id);
CREATE INDEX ix_appointments_clinic_id_vet_user_id ON appointments (clinic_id, vet_user_id);
CREATE INDEX ix_appointments_clinic_id_created_by ON appointments (clinic_id, created_by);
CREATE TABLE vaccinations (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  patient_id INTEGER NOT NULL,
  visit_id INTEGER,
  vaccine_name VARCHAR(150) NOT NULL,
  product_id INTEGER,
  batch_id INTEGER,
  given_on TEXT NOT NULL CHECK (given_on IS NULL OR COALESCE(date(given_on) = given_on, 0)),
  next_due_on TEXT CHECK (next_due_on IS NULL OR COALESCE(date(next_due_on) = next_due_on, 0)),
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  created_by INTEGER,
  CONSTRAINT uq_vaccinations_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_vaccinations_patient_id FOREIGN KEY (clinic_id, patient_id) REFERENCES patients (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_vaccinations_visit_id FOREIGN KEY (clinic_id, visit_id) REFERENCES visits (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_vaccinations_product_id FOREIGN KEY (clinic_id, product_id) REFERENCES products (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_vaccinations_batch_id FOREIGN KEY (clinic_id, batch_id) REFERENCES stock_batches (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_vaccinations_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_vaccinations_clinic_id_next_due_on ON vaccinations (clinic_id, next_due_on);
CREATE INDEX ix_vaccinations_clinic_id_patient_id ON vaccinations (clinic_id, patient_id);
CREATE INDEX ix_vaccinations_clinic_id_visit_id ON vaccinations (clinic_id, visit_id);
CREATE INDEX ix_vaccinations_clinic_id_product_id ON vaccinations (clinic_id, product_id);
CREATE INDEX ix_vaccinations_clinic_id_batch_id ON vaccinations (clinic_id, batch_id);
CREATE INDEX ix_vaccinations_clinic_id_created_by ON vaccinations (clinic_id, created_by);
CREATE TABLE vaccination_followups (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  patient_id INTEGER NOT NULL,
  vaccination_id INTEGER,
  vaccine_name VARCHAR(150) NOT NULL,
  due_on TEXT NOT NULL CHECK (due_on IS NULL OR COALESCE(date(due_on) = due_on, 0)),
  contacted_by INTEGER NOT NULL,
  contacted_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (contacted_at IS NULL OR COALESCE(datetime(contacted_at) = contacted_at, 0)),
  outcome VARCHAR(20) NOT NULL CHECK (outcome IN ('booked','refused','no_answer')),
  note VARCHAR(500),
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  CONSTRAINT uq_vaccination_followups_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_vaccination_followups_patient_id FOREIGN KEY (clinic_id, patient_id) REFERENCES patients (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_vaccination_followups_vaccination_id FOREIGN KEY (clinic_id, vaccination_id) REFERENCES vaccinations (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_vaccination_followups_contacted_by FOREIGN KEY (clinic_id, contacted_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_vaccination_followups_patient ON vaccination_followups (clinic_id, patient_id);

CREATE TABLE schema_migrations (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  version VARCHAR(100) NOT NULL,
  checksum VARCHAR(64) NOT NULL,
  applied_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (applied_at IS NULL OR COALESCE(datetime(applied_at) = applied_at, 0)),
  CONSTRAINT uq_schema_migrations_version UNIQUE (version)
);
CREATE TABLE notification_reads (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  user_id INTEGER NOT NULL,
  notif_key VARCHAR(120) NOT NULL,
  read_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (read_at IS NULL OR COALESCE(datetime(read_at) = read_at, 0)),
  CONSTRAINT uq_notification_reads UNIQUE (clinic_id, user_id, notif_key),
  CONSTRAINT fk_notification_reads_user FOREIGN KEY (clinic_id, user_id) REFERENCES users (clinic_id, id) ON DELETE CASCADE
);
CREATE INDEX ix_notification_reads_user ON notification_reads (clinic_id, user_id);

-- 0008: الفحص الكامل — العلامات الحيوية، حقول زيادة حسب النوع، حقن العيادة، والمرفقات.
CREATE TABLE species_exam_fields (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  species_code VARCHAR(30) NOT NULL,
  code VARCHAR(40) NOT NULL,
  label_ar VARCHAR(100) NOT NULL,
  kind VARCHAR(10) NOT NULL DEFAULT 'text' CHECK (kind IN ('text','number','select')),
  unit VARCHAR(20),
  options VARCHAR(255),
  sort_order INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),
  CONSTRAINT uq_species_exam_fields_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_species_exam_fields_code UNIQUE (clinic_id, species_code, code)
);
CREATE INDEX ix_species_exam_fields_lookup ON species_exam_fields (clinic_id, species_code, sort_order);
CREATE TABLE visit_attachments (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clinic_id INTEGER NOT NULL,
  visit_id INTEGER NOT NULL,
  kind VARCHAR(20) NOT NULL DEFAULT 'photo' CHECK (kind IN ('xray','photo','doc')),
  filename VARCHAR(255) NOT NULL,
  mime VARCHAR(100) NOT NULL,
  byte_size INTEGER NOT NULL CHECK (byte_size > 0),
  sha256 VARCHAR(64) NOT NULL,
  storage_key VARCHAR(160) NOT NULL,
  note VARCHAR(255),
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),
  created_by INTEGER,
  CONSTRAINT uq_visit_attachments_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_visit_attachments_storage_key UNIQUE (storage_key),
  CONSTRAINT fk_visit_attachments_visit_id FOREIGN KEY (clinic_id, visit_id) REFERENCES visits (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_visit_attachments_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_visit_attachments_clinic_id_visit_id ON visit_attachments (clinic_id, visit_id);
CREATE INDEX ix_visit_attachments_clinic_id_created_by ON visit_attachments (clinic_id, created_by);
