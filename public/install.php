<?php
declare(strict_types=1);

/*
 * Clinic installer (database layer only). One file, two ways to run it:
 *
 *   Web wizard (primary): put install.php in public/ (or the project root on a host
 *   that allows nothing above public_html), open it in a browser, follow 5 steps.
 *   CLI:  php install.php --help
 *
 * The wizard asks for a key stored on the server (storage/install.key) before it does
 * anything, uses a CSRF token, never prints passwords, and locks itself when done
 * (config/installed.lock, and it renames itself to install.php.locked when it can).
 * Delete it afterwards.
 */

if (PHP_VERSION_ID < 80200) {
    http_response_code(500);
    echo 'PHP 8.2 or newer is required. Found ' . PHP_VERSION . "\n";
    exit(1);
}

const SCHEMA_VERSION = '0001_initial';
const DOCROOT_NAMES = ['public', 'public_html', 'www', 'htdocs', 'html', 'httpdocs', 'wwwroot', 'web'];
const PRIVATE_DIRS = ['src', 'config', 'storage', 'migrations', 'bin', 'templates', 'lang', 'tests', 'deploy', 'docs'];
const APPEND_ONLY = ['audit_log', 'stock_movements', 'payments', 'visit_addenda', 'vaccination_followups'];
const READ_ONLY = ['permissions', 'schema_migrations'];

const SQL_SQLITE = <<<'SQL'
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
SQL;

const SQL_MYSQL = <<<'SQL'
-- Clinic schema, engine: mysql. Generated; statements end with ";" at end of line.
-- Money is integer minor units (cents). Timestamps are UTC.
CREATE TABLE clinics (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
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
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT uq_clinics_slug UNIQUE (slug),
  CONSTRAINT ck_clinics_1 CHECK (slug = LOWER(slug))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE users (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  username VARCHAR(64) NOT NULL,
  display_name VARCHAR(100) NOT NULL,
  email VARCHAR(255),
  password_hash VARCHAR(255) NOT NULL,
  active TINYINT NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  last_login_at DATETIME,
  failed_count INT NOT NULL DEFAULT 0 CHECK (failed_count >= 0),
  locked_until DATETIME,
  password_changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  must_change_password TINYINT NOT NULL DEFAULT 0 CHECK (must_change_password IN (0,1)),
  theme VARCHAR(10) NOT NULL DEFAULT 'light' CHECK (theme IN ('light','dark','system')),
  totp_secret_enc TEXT,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  deleted_at DATETIME,
  CONSTRAINT uq_users_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_users_clinic_id_username UNIQUE (clinic_id, username),
  CONSTRAINT uq_users_clinic_id_email UNIQUE (clinic_id, email),
  CONSTRAINT ck_users_1 CHECK (username = LOWER(username)),
  CONSTRAINT fk_users_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_users_clinic_id_created_by ON users (clinic_id, created_by);
CREATE TABLE settings (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  setting_key VARCHAR(100) NOT NULL,
  setting_value TEXT,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  CONSTRAINT uq_settings_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_settings_clinic_id_setting_key UNIQUE (clinic_id, setting_key),
  CONSTRAINT fk_settings_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_settings_clinic_id_created_by ON settings (clinic_id, created_by);
CREATE TABLE roles (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  code VARCHAR(40) NOT NULL,
  name_en VARCHAR(100) NOT NULL,
  name_ar VARCHAR(100) NOT NULL,
  is_system TINYINT NOT NULL DEFAULT 1 CHECK (is_system IN (0,1)),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  CONSTRAINT uq_roles_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_roles_clinic_id_code UNIQUE (clinic_id, code),
  CONSTRAINT fk_roles_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_roles_clinic_id_created_by ON roles (clinic_id, created_by);
CREATE TABLE permissions (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(60) NOT NULL,
  description_en VARCHAR(255) NOT NULL,
  description_ar VARCHAR(255) NOT NULL,
  CONSTRAINT uq_permissions_code UNIQUE (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE role_permissions (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  role_id BIGINT NOT NULL,
  permission_id BIGINT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT uq_role_permissions_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_role_permissions_role_id_permission_id UNIQUE (role_id, permission_id),
  CONSTRAINT fk_role_permissions_role_id FOREIGN KEY (clinic_id, role_id) REFERENCES roles (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_role_permissions_permission_id FOREIGN KEY (permission_id) REFERENCES permissions (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_role_permissions_clinic_id_role_id ON role_permissions (clinic_id, role_id);
CREATE INDEX ix_role_permissions_permission_id ON role_permissions (permission_id);
CREATE TABLE user_roles (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  user_id BIGINT NOT NULL,
  role_id BIGINT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT uq_user_roles_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_user_roles_user_id_role_id UNIQUE (user_id, role_id),
  CONSTRAINT fk_user_roles_user_id FOREIGN KEY (clinic_id, user_id) REFERENCES users (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_user_roles_role_id FOREIGN KEY (clinic_id, role_id) REFERENCES roles (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_user_roles_clinic_id_user_id ON user_roles (clinic_id, user_id);
CREATE INDEX ix_user_roles_clinic_id_role_id ON user_roles (clinic_id, role_id);
CREATE TABLE login_attempts (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  username VARCHAR(64) NOT NULL,
  ip VARCHAR(45),
  success TINYINT NOT NULL DEFAULT 0 CHECK (success IN (0,1)),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  CONSTRAINT uq_login_attempts_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_login_attempts_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_login_attempts_clinic_id_username_created_at ON login_attempts (clinic_id, username, created_at);
CREATE INDEX ix_login_attempts_ip_created_at ON login_attempts (ip, created_at);
CREATE INDEX ix_login_attempts_clinic_id_created_by ON login_attempts (clinic_id, created_by);
CREATE TABLE password_resets (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  user_id BIGINT NOT NULL,
  token_hash VARCHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  CONSTRAINT uq_password_resets_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_password_resets_token_hash UNIQUE (token_hash),
  CONSTRAINT fk_password_resets_user_id FOREIGN KEY (clinic_id, user_id) REFERENCES users (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_password_resets_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_password_resets_clinic_id_user_id ON password_resets (clinic_id, user_id);
CREATE INDEX ix_password_resets_clinic_id_created_by ON password_resets (clinic_id, created_by);
CREATE TABLE audit_log (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  user_id BIGINT,
  action VARCHAR(60) NOT NULL,
  entity VARCHAR(40),
  entity_id BIGINT,
  ip VARCHAR(45),
  details TEXT,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  CONSTRAINT uq_audit_log_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_audit_log_user_id FOREIGN KEY (clinic_id, user_id) REFERENCES users (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_audit_log_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_audit_log_clinic_id_entity_entity_id ON audit_log (clinic_id, entity, entity_id);
CREATE INDEX ix_audit_log_clinic_id_created_at ON audit_log (clinic_id, created_at);
CREATE INDEX ix_audit_log_clinic_id_user_id ON audit_log (clinic_id, user_id);
CREATE INDEX ix_audit_log_clinic_id_created_by ON audit_log (clinic_id, created_by);
CREATE TABLE species (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  code VARCHAR(40) NOT NULL,
  name_ar VARCHAR(100) NOT NULL,
  name_en VARCHAR(100) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  active TINYINT NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  CONSTRAINT uq_species_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_species_clinic_id_code UNIQUE (clinic_id, code),
  CONSTRAINT fk_species_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_species_clinic_id_created_by ON species (clinic_id, created_by);
CREATE TABLE coat_types (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  code VARCHAR(40) NOT NULL,
  name_ar VARCHAR(100) NOT NULL,
  name_en VARCHAR(100) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  active TINYINT NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  CONSTRAINT uq_coat_types_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_coat_types_clinic_id_code UNIQUE (clinic_id, code),
  CONSTRAINT fk_coat_types_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_coat_types_clinic_id_created_by ON coat_types (clinic_id, created_by);
CREATE TABLE microchip_registries (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  code VARCHAR(40) NOT NULL,
  name_ar VARCHAR(100) NOT NULL,
  name_en VARCHAR(100) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  active TINYINT NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  CONSTRAINT uq_microchip_registries_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_microchip_registries_clinic_id_code UNIQUE (clinic_id, code),
  CONSTRAINT fk_microchip_registries_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_microchip_registries_clinic_id_created_by ON microchip_registries (clinic_id, created_by);
CREATE TABLE body_systems (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  code VARCHAR(40) NOT NULL,
  name_ar VARCHAR(100) NOT NULL,
  name_en VARCHAR(100) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  active TINYINT NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  CONSTRAINT uq_body_systems_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_body_systems_clinic_id_code UNIQUE (clinic_id, code),
  CONSTRAINT fk_body_systems_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_body_systems_clinic_id_created_by ON body_systems (clinic_id, created_by);
CREATE TABLE product_categories (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  code VARCHAR(40) NOT NULL,
  name_ar VARCHAR(100) NOT NULL,
  name_en VARCHAR(100) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  active TINYINT NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  CONSTRAINT uq_product_categories_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_product_categories_clinic_id_code UNIQUE (clinic_id, code),
  CONSTRAINT fk_product_categories_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_product_categories_clinic_id_created_by ON product_categories (clinic_id, created_by);
CREATE TABLE breeds (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  species_id BIGINT NOT NULL,
  name_ar VARCHAR(100) NOT NULL,
  name_en VARCHAR(100) NOT NULL,
  active TINYINT NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  CONSTRAINT uq_breeds_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_breeds_clinic_id_species_id_name_en UNIQUE (clinic_id, species_id, name_en),
  CONSTRAINT fk_breeds_species_id FOREIGN KEY (clinic_id, species_id) REFERENCES species (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_breeds_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_breeds_clinic_id_created_by ON breeds (clinic_id, created_by);
CREATE TABLE owners (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  full_name VARCHAR(255) NOT NULL,
  phone_mobile VARCHAR(20) NOT NULL,
  phone_alt VARCHAR(20),
  email VARCHAR(255),
  address TEXT,
  notes TEXT,
  status VARCHAR(10) NOT NULL DEFAULT 'active' CHECK (status IN ('active','inactive')),
  registered_on DATE NOT NULL DEFAULT (UTC_DATE()),
  legacy_code VARCHAR(17),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  deleted_at DATETIME,
  CONSTRAINT uq_owners_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_owners_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_owners_clinic_id_phone_mobile ON owners (clinic_id, phone_mobile);
CREATE INDEX ix_owners_clinic_id_full_name ON owners (clinic_id, full_name);
CREATE INDEX ix_owners_clinic_id_status ON owners (clinic_id, status);
CREATE INDEX ix_owners_clinic_id_created_by ON owners (clinic_id, created_by);
CREATE TABLE patients (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  owner_id BIGINT NOT NULL,
  name VARCHAR(100) NOT NULL,
  species_id BIGINT NOT NULL,
  breed_id BIGINT,
  breed_text VARCHAR(100),
  sex VARCHAR(10) NOT NULL DEFAULT 'unknown' CHECK (sex IN ('male','female','unknown')),
  color VARCHAR(60),
  coat_type_id BIGINT,
  birth_date DATE,
  birth_date_approx TINYINT NOT NULL DEFAULT 0 CHECK (birth_date_approx IN (0,1)),
  microchip_no VARCHAR(20),
  microchip_registry_id BIGINT,
  temperament VARCHAR(100),
  neutered TINYINT NOT NULL DEFAULT 0 CHECK (neutered IN (0,1)),
  deceased_on DATE,
  notes TEXT,
  legacy_code VARCHAR(17),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  deleted_at DATETIME,
  CONSTRAINT uq_patients_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_patients_clinic_id_microchip_no UNIQUE (clinic_id, microchip_no),
  CONSTRAINT fk_patients_owner_id FOREIGN KEY (clinic_id, owner_id) REFERENCES owners (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_patients_species_id FOREIGN KEY (clinic_id, species_id) REFERENCES species (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_patients_breed_id FOREIGN KEY (clinic_id, breed_id) REFERENCES breeds (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_patients_coat_type_id FOREIGN KEY (clinic_id, coat_type_id) REFERENCES coat_types (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_patients_microchip_registry_id FOREIGN KEY (clinic_id, microchip_registry_id) REFERENCES microchip_registries (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_patients_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_patients_clinic_id_name ON patients (clinic_id, name);
CREATE INDEX ix_patients_clinic_id_owner_id ON patients (clinic_id, owner_id);
CREATE INDEX ix_patients_clinic_id_species_id ON patients (clinic_id, species_id);
CREATE INDEX ix_patients_clinic_id_breed_id ON patients (clinic_id, breed_id);
CREATE INDEX ix_patients_clinic_id_coat_type_id ON patients (clinic_id, coat_type_id);
CREATE INDEX ix_patients_clinic_id_microchip_registry_id ON patients (clinic_id, microchip_registry_id);
CREATE INDEX ix_patients_clinic_id_created_by ON patients (clinic_id, created_by);
CREATE TABLE visits (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  patient_id BIGINT NOT NULL,
  vet_user_id BIGINT,
  visit_at DATETIME NOT NULL,
  weight_g INT CHECK (weight_g IS NULL OR weight_g > 0),
  symptoms_enc TEXT,
  diagnosis_enc TEXT,
  treatment_enc TEXT,
  notes_enc TEXT,
  temp_c DECIMAL(4,1),
  heart_rate INT,
  resp_rate INT,
  mucous VARCHAR(20),
  crt VARCHAR(10),
  hydration VARCHAR(20),
  bcs TINYINT,
  pain TINYINT,
  extras_enc TEXT,
  follow_up_appointment_id BIGINT,
  exam_enc TEXT,
  follow_up_on DATE,
  appointment_id BIGINT,
  key_version INTEGER NOT NULL DEFAULT 1,
  status VARCHAR(10) NOT NULL DEFAULT 'open' CHECK (status IN ('open','closed')),
  closed_at DATETIME,
  legacy_code VARCHAR(17),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  CONSTRAINT uq_visits_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_visits_patient_id FOREIGN KEY (clinic_id, patient_id) REFERENCES patients (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_visits_vet_user_id FOREIGN KEY (clinic_id, vet_user_id) REFERENCES users (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_visits_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_visits_clinic_id_patient_id_visit_at ON visits (clinic_id, patient_id, visit_at);
CREATE INDEX ix_visits_clinic_id_visit_at ON visits (clinic_id, visit_at);
CREATE INDEX ix_visits_clinic_id_vet_user_id ON visits (clinic_id, vet_user_id);
CREATE INDEX ix_visits_clinic_id_appointment_id ON visits (clinic_id, appointment_id);
CREATE INDEX ix_visits_clinic_id_follow_up_appointment_id ON visits (clinic_id, follow_up_appointment_id);
CREATE INDEX ix_visits_clinic_id_created_by ON visits (clinic_id, created_by);
CREATE TABLE visit_systems (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  visit_id BIGINT NOT NULL,
  body_system_id BIGINT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT uq_visit_systems_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_visit_systems_visit_id_body_system_id UNIQUE (visit_id, body_system_id),
  CONSTRAINT fk_visit_systems_visit_id FOREIGN KEY (clinic_id, visit_id) REFERENCES visits (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_visit_systems_body_system_id FOREIGN KEY (clinic_id, body_system_id) REFERENCES body_systems (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_visit_systems_clinic_id_visit_id ON visit_systems (clinic_id, visit_id);
CREATE INDEX ix_visit_systems_clinic_id_body_system_id ON visit_systems (clinic_id, body_system_id);
CREATE TABLE visit_addenda (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  visit_id BIGINT NOT NULL,
  note_enc TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  CONSTRAINT uq_visit_addenda_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_visit_addenda_visit_id FOREIGN KEY (clinic_id, visit_id) REFERENCES visits (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_visit_addenda_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_visit_addenda_clinic_id_visit_id ON visit_addenda (clinic_id, visit_id);
CREATE INDEX ix_visit_addenda_clinic_id_created_by ON visit_addenda (clinic_id, created_by);
CREATE TABLE suppliers (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  name VARCHAR(150) NOT NULL,
  phone VARCHAR(20),
  email VARCHAR(255),
  address VARCHAR(255),
  notes TEXT,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  deleted_at DATETIME,
  CONSTRAINT uq_suppliers_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_suppliers_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_suppliers_clinic_id_created_by ON suppliers (clinic_id, created_by);
CREATE TABLE products (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  sku VARCHAR(40) NOT NULL,
  name VARCHAR(255) NOT NULL,
  category_id BIGINT,
  default_supplier_id BIGINT,
  unit VARCHAR(20) NOT NULL DEFAULT 'unit',
  sell_price_cents BIGINT NOT NULL DEFAULT 0 CHECK (sell_price_cents >= 0),
  reorder_level INT NOT NULL DEFAULT 0 CHECK (reorder_level >= 0),
  is_drug TINYINT NOT NULL DEFAULT 0 CHECK (is_drug IN (0,1)),
  active TINYINT NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  deleted_at DATETIME,
  CONSTRAINT uq_products_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_products_clinic_id_sku UNIQUE (clinic_id, sku),
  CONSTRAINT fk_products_category_id FOREIGN KEY (clinic_id, category_id) REFERENCES product_categories (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_products_default_supplier_id FOREIGN KEY (clinic_id, default_supplier_id) REFERENCES suppliers (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_products_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_products_clinic_id_name ON products (clinic_id, name);
CREATE INDEX ix_products_clinic_id_category_id ON products (clinic_id, category_id);
CREATE INDEX ix_products_clinic_id_default_supplier_id ON products (clinic_id, default_supplier_id);
CREATE INDEX ix_products_clinic_id_created_by ON products (clinic_id, created_by);
CREATE TABLE stock_batches (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  product_id BIGINT NOT NULL,
  supplier_id BIGINT,
  batch_no VARCHAR(60),
  received_on DATE NOT NULL DEFAULT (UTC_DATE()),
  expires_on DATE,
  qty_received INT NOT NULL CHECK (qty_received > 0),
  cost_cents BIGINT NOT NULL DEFAULT 0 CHECK (cost_cents >= 0),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  CONSTRAINT uq_stock_batches_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_stock_batches_product_id FOREIGN KEY (clinic_id, product_id) REFERENCES products (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_stock_batches_supplier_id FOREIGN KEY (clinic_id, supplier_id) REFERENCES suppliers (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_stock_batches_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_stock_batches_clinic_id_expires_on ON stock_batches (clinic_id, expires_on);
CREATE INDEX ix_stock_batches_clinic_id_product_id ON stock_batches (clinic_id, product_id);
CREATE INDEX ix_stock_batches_clinic_id_supplier_id ON stock_batches (clinic_id, supplier_id);
CREATE INDEX ix_stock_batches_clinic_id_created_by ON stock_batches (clinic_id, created_by);
CREATE TABLE visit_medications (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  visit_id BIGINT NOT NULL,
  product_id BIGINT,
  drug_name VARCHAR(255) NOT NULL,
  batch_id BIGINT,
  qty INT NOT NULL DEFAULT 1 CHECK (qty > 0),
  dose VARCHAR(100),
  frequency VARCHAR(100),
  duration VARCHAR(100),
  instructions TEXT,
  route VARCHAR(20),
  injected_in_clinic TINYINT NOT NULL DEFAULT 0,
  sort_order INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  CONSTRAINT uq_visit_medications_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_visit_medications_visit_id FOREIGN KEY (clinic_id, visit_id) REFERENCES visits (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_visit_medications_product_id FOREIGN KEY (clinic_id, product_id) REFERENCES products (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_visit_medications_batch_id FOREIGN KEY (clinic_id, batch_id) REFERENCES stock_batches (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_visit_medications_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_visit_medications_clinic_id_visit_id ON visit_medications (clinic_id, visit_id);
CREATE INDEX ix_visit_medications_clinic_id_product_id ON visit_medications (clinic_id, product_id);
CREATE INDEX ix_visit_medications_clinic_id_batch_id ON visit_medications (clinic_id, batch_id);
CREATE INDEX ix_visit_medications_clinic_id_created_by ON visit_medications (clinic_id, created_by);
CREATE TABLE invoices (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  number INT CHECK (number IS NULL OR number > 0),
  owner_id BIGINT NOT NULL,
  visit_id BIGINT,
  status VARCHAR(10) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','issued','paid','void')),
  subtotal_cents BIGINT NOT NULL DEFAULT 0 CHECK (subtotal_cents >= 0),
  discount_cents BIGINT NOT NULL DEFAULT 0 CHECK (discount_cents >= 0),
  tax_cents BIGINT NOT NULL DEFAULT 0 CHECK (tax_cents >= 0),
  total_cents BIGINT NOT NULL DEFAULT 0 CHECK (total_cents >= 0),
  issued_at DATETIME,
  voided_at DATETIME,
  void_reason TEXT,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  CONSTRAINT uq_invoices_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_invoices_clinic_id_number UNIQUE (clinic_id, number),
  CONSTRAINT ck_invoices_1 CHECK (total_cents = subtotal_cents - discount_cents + tax_cents),
  CONSTRAINT ck_invoices_2 CHECK (status <> 'void' OR void_reason IS NOT NULL),
  CONSTRAINT ck_invoices_3 CHECK (status = 'draft' OR number IS NOT NULL),
  CONSTRAINT fk_invoices_owner_id FOREIGN KEY (clinic_id, owner_id) REFERENCES owners (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_invoices_visit_id FOREIGN KEY (clinic_id, visit_id) REFERENCES visits (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_invoices_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_invoices_clinic_id_status_issued_at ON invoices (clinic_id, status, issued_at);
CREATE INDEX ix_invoices_clinic_id_owner_id ON invoices (clinic_id, owner_id);
CREATE INDEX ix_invoices_clinic_id_visit_id ON invoices (clinic_id, visit_id);
CREATE INDEX ix_invoices_clinic_id_created_by ON invoices (clinic_id, created_by);
CREATE TABLE invoice_items (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  invoice_id BIGINT NOT NULL,
  product_id BIGINT,
  description VARCHAR(255) NOT NULL,
  qty INT NOT NULL DEFAULT 1 CHECK (qty > 0),
  unit_price_cents BIGINT NOT NULL CHECK (unit_price_cents >= 0),
  line_total_cents BIGINT NOT NULL CHECK (line_total_cents >= 0),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  CONSTRAINT uq_invoice_items_tenant UNIQUE (clinic_id, id),
  CONSTRAINT ck_invoice_items_1 CHECK (line_total_cents = qty * unit_price_cents),
  CONSTRAINT fk_invoice_items_invoice_id FOREIGN KEY (clinic_id, invoice_id) REFERENCES invoices (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_invoice_items_product_id FOREIGN KEY (clinic_id, product_id) REFERENCES products (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_invoice_items_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_invoice_items_clinic_id_invoice_id ON invoice_items (clinic_id, invoice_id);
CREATE INDEX ix_invoice_items_clinic_id_product_id ON invoice_items (clinic_id, product_id);
CREATE INDEX ix_invoice_items_clinic_id_created_by ON invoice_items (clinic_id, created_by);
CREATE TABLE payments (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  invoice_id BIGINT NOT NULL,
  amount_cents BIGINT NOT NULL CHECK (amount_cents > 0),
  method VARCHAR(10) NOT NULL CHECK (method IN ('cash','card','transfer')),
  paid_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  note VARCHAR(255),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  CONSTRAINT uq_payments_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_payments_invoice_id FOREIGN KEY (clinic_id, invoice_id) REFERENCES invoices (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_payments_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_payments_clinic_id_invoice_id ON payments (clinic_id, invoice_id);
CREATE INDEX ix_payments_clinic_id_created_by ON payments (clinic_id, created_by);
CREATE TABLE stock_movements (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  product_id BIGINT NOT NULL,
  batch_id BIGINT,
  qty_delta INT NOT NULL CHECK (qty_delta <> 0),
  reason VARCHAR(10) NOT NULL CHECK (reason IN ('receive','dispense','adjust','expire','return')),
  visit_id BIGINT,
  invoice_id BIGINT,
  note VARCHAR(255),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  CONSTRAINT uq_stock_movements_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_stock_movements_product_id FOREIGN KEY (clinic_id, product_id) REFERENCES products (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_stock_movements_batch_id FOREIGN KEY (clinic_id, batch_id) REFERENCES stock_batches (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_stock_movements_visit_id FOREIGN KEY (clinic_id, visit_id) REFERENCES visits (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_stock_movements_invoice_id FOREIGN KEY (clinic_id, invoice_id) REFERENCES invoices (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_stock_movements_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_stock_movements_clinic_id_product_id_created_at ON stock_movements (clinic_id, product_id, created_at);
CREATE INDEX ix_stock_movements_clinic_id_batch_id ON stock_movements (clinic_id, batch_id);
CREATE INDEX ix_stock_movements_clinic_id_visit_id ON stock_movements (clinic_id, visit_id);
CREATE INDEX ix_stock_movements_clinic_id_invoice_id ON stock_movements (clinic_id, invoice_id);
CREATE INDEX ix_stock_movements_clinic_id_created_by ON stock_movements (clinic_id, created_by);
CREATE TABLE appointments (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  owner_id BIGINT NOT NULL,
  patient_id BIGINT,
  vet_user_id BIGINT,
  starts_at DATETIME NOT NULL,
  duration_min INT NOT NULL DEFAULT 30 CHECK (duration_min > 0),
  reason VARCHAR(255),
  status VARCHAR(10) NOT NULL DEFAULT 'booked' CHECK (status IN ('booked','arrived','done','cancelled','no_show')),
  reminder_sent_at DATETIME,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  CONSTRAINT uq_appointments_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_appointments_owner_id FOREIGN KEY (clinic_id, owner_id) REFERENCES owners (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_appointments_patient_id FOREIGN KEY (clinic_id, patient_id) REFERENCES patients (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_appointments_vet_user_id FOREIGN KEY (clinic_id, vet_user_id) REFERENCES users (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_appointments_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_appointments_clinic_id_starts_at ON appointments (clinic_id, starts_at);
CREATE INDEX ix_appointments_clinic_id_owner_id ON appointments (clinic_id, owner_id);
CREATE INDEX ix_appointments_clinic_id_patient_id ON appointments (clinic_id, patient_id);
CREATE INDEX ix_appointments_clinic_id_vet_user_id ON appointments (clinic_id, vet_user_id);
CREATE INDEX ix_appointments_clinic_id_created_by ON appointments (clinic_id, created_by);
CREATE TABLE vaccinations (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  patient_id BIGINT NOT NULL,
  visit_id BIGINT,
  vaccine_name VARCHAR(150) NOT NULL,
  product_id BIGINT,
  batch_id BIGINT,
  given_on DATE NOT NULL,
  next_due_on DATE,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  CONSTRAINT uq_vaccinations_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_vaccinations_patient_id FOREIGN KEY (clinic_id, patient_id) REFERENCES patients (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_vaccinations_visit_id FOREIGN KEY (clinic_id, visit_id) REFERENCES visits (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_vaccinations_product_id FOREIGN KEY (clinic_id, product_id) REFERENCES products (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_vaccinations_batch_id FOREIGN KEY (clinic_id, batch_id) REFERENCES stock_batches (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_vaccinations_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_vaccinations_clinic_id_next_due_on ON vaccinations (clinic_id, next_due_on);
CREATE INDEX ix_vaccinations_clinic_id_patient_id ON vaccinations (clinic_id, patient_id);
CREATE INDEX ix_vaccinations_clinic_id_visit_id ON vaccinations (clinic_id, visit_id);
CREATE INDEX ix_vaccinations_clinic_id_product_id ON vaccinations (clinic_id, product_id);
CREATE INDEX ix_vaccinations_clinic_id_batch_id ON vaccinations (clinic_id, batch_id);
CREATE INDEX ix_vaccinations_clinic_id_created_by ON vaccinations (clinic_id, created_by);
CREATE TABLE vaccination_followups (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  patient_id BIGINT NOT NULL,
  vaccination_id BIGINT,
  vaccine_name VARCHAR(150) NOT NULL,
  due_on DATE NOT NULL,
  contacted_by BIGINT NOT NULL,
  contacted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  outcome VARCHAR(20) NOT NULL,
  note VARCHAR(500),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT uq_vaccination_followups_tenant UNIQUE (clinic_id, id),
  CONSTRAINT ck_vaccination_followups_outcome CHECK (outcome IN ('booked','refused','no_answer')),
  CONSTRAINT fk_vaccination_followups_patient_id FOREIGN KEY (clinic_id, patient_id) REFERENCES patients (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_vaccination_followups_vaccination_id FOREIGN KEY (clinic_id, vaccination_id) REFERENCES vaccinations (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_vaccination_followups_contacted_by FOREIGN KEY (clinic_id, contacted_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_vaccination_followups_patient ON vaccination_followups (clinic_id, patient_id);

CREATE TABLE schema_migrations (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  version VARCHAR(100) NOT NULL,
  checksum VARCHAR(64) NOT NULL,
  applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT uq_schema_migrations_version UNIQUE (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE notification_reads (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  user_id BIGINT NOT NULL,
  notif_key VARCHAR(120) NOT NULL,
  read_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT uq_notification_reads UNIQUE (clinic_id, user_id, notif_key),
  CONSTRAINT fk_notification_reads_user FOREIGN KEY (clinic_id, user_id) REFERENCES users (clinic_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_notification_reads_user ON notification_reads (clinic_id, user_id);
-- الفحص مربوط بالموعد: القيد هنا لأن جدول appointments بيتعمل بعد visits في الملف ده.
ALTER TABLE visits ADD CONSTRAINT fk_visits_appointment_id FOREIGN KEY (clinic_id, appointment_id) REFERENCES appointments (clinic_id, id) ON DELETE RESTRICT;

-- 0008: الفحص الكامل — العلامات الحيوية، حقول زيادة حسب النوع، حقن العيادة، والمرفقات.
CREATE TABLE species_exam_fields (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  species_code VARCHAR(30) NOT NULL,
  code VARCHAR(40) NOT NULL,
  label_ar VARCHAR(100) NOT NULL,
  kind VARCHAR(10) NOT NULL DEFAULT 'text',
  unit VARCHAR(20),
  options VARCHAR(255),
  sort_order INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT uq_species_exam_fields_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_species_exam_fields_code UNIQUE (clinic_id, species_code, code),
  CONSTRAINT ck_species_exam_fields_kind CHECK (kind IN ('text','number','select'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_species_exam_fields_lookup ON species_exam_fields (clinic_id, species_code, sort_order);
CREATE TABLE visit_attachments (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  visit_id BIGINT NOT NULL,
  kind VARCHAR(20) NOT NULL DEFAULT 'photo',
  filename VARCHAR(255) NOT NULL,
  mime VARCHAR(100) NOT NULL,
  byte_size BIGINT NOT NULL,
  sha256 VARCHAR(64) NOT NULL,
  storage_key VARCHAR(160) NOT NULL,
  note VARCHAR(255),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT,
  CONSTRAINT uq_visit_attachments_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_visit_attachments_storage_key UNIQUE (storage_key),
  CONSTRAINT ck_visit_attachments_kind CHECK (kind IN ('xray','photo','doc')),
  CONSTRAINT ck_visit_attachments_size CHECK (byte_size > 0),
  CONSTRAINT fk_visit_attachments_visit_id FOREIGN KEY (clinic_id, visit_id) REFERENCES visits (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_visit_attachments_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_visit_attachments_clinic_id_visit_id ON visit_attachments (clinic_id, visit_id);
CREATE INDEX ix_visit_attachments_clinic_id_created_by ON visit_attachments (clinic_id, created_by);
SQL;

const SQL_PGSQL = <<<'SQL'
-- Clinic schema, engine: pgsql. Generated; statements end with ";" at end of line.
-- Money is integer minor units (cents). Timestamps are UTC.
CREATE TABLE clinics (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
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
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  CONSTRAINT uq_clinics_slug UNIQUE (slug),
  CONSTRAINT ck_clinics_1 CHECK (slug = LOWER(slug))
);
CREATE TABLE users (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  username VARCHAR(64) NOT NULL,
  display_name VARCHAR(100) NOT NULL,
  email VARCHAR(255),
  password_hash VARCHAR(255) NOT NULL,
  active SMALLINT NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  last_login_at TIMESTAMP,
  failed_count INTEGER NOT NULL DEFAULT 0 CHECK (failed_count >= 0),
  locked_until TIMESTAMP,
  password_changed_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  must_change_password SMALLINT NOT NULL DEFAULT 0 CHECK (must_change_password IN (0,1)),
  theme VARCHAR(10) NOT NULL DEFAULT 'light' CHECK (theme IN ('light','dark','system')),
  totp_secret_enc TEXT,
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
  deleted_at TIMESTAMP,
  CONSTRAINT uq_users_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_users_clinic_id_username UNIQUE (clinic_id, username),
  CONSTRAINT uq_users_clinic_id_email UNIQUE (clinic_id, email),
  CONSTRAINT ck_users_1 CHECK (username = LOWER(username)),
  CONSTRAINT fk_users_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_users_clinic_id_created_by ON users (clinic_id, created_by);
CREATE TABLE settings (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  setting_key VARCHAR(100) NOT NULL,
  setting_value TEXT,
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
  CONSTRAINT uq_settings_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_settings_clinic_id_setting_key UNIQUE (clinic_id, setting_key),
  CONSTRAINT fk_settings_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_settings_clinic_id_created_by ON settings (clinic_id, created_by);
CREATE TABLE roles (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  code VARCHAR(40) NOT NULL,
  name_en VARCHAR(100) NOT NULL,
  name_ar VARCHAR(100) NOT NULL,
  is_system SMALLINT NOT NULL DEFAULT 1 CHECK (is_system IN (0,1)),
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
  CONSTRAINT uq_roles_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_roles_clinic_id_code UNIQUE (clinic_id, code),
  CONSTRAINT fk_roles_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_roles_clinic_id_created_by ON roles (clinic_id, created_by);
CREATE TABLE permissions (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  code VARCHAR(60) NOT NULL,
  description_en VARCHAR(255) NOT NULL,
  description_ar VARCHAR(255) NOT NULL,
  CONSTRAINT uq_permissions_code UNIQUE (code)
);
CREATE TABLE role_permissions (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  role_id BIGINT NOT NULL,
  permission_id BIGINT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  CONSTRAINT uq_role_permissions_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_role_permissions_role_id_permission_id UNIQUE (role_id, permission_id),
  CONSTRAINT fk_role_permissions_role_id FOREIGN KEY (clinic_id, role_id) REFERENCES roles (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_role_permissions_permission_id FOREIGN KEY (permission_id) REFERENCES permissions (id) ON DELETE RESTRICT
);
CREATE INDEX ix_role_permissions_clinic_id_role_id ON role_permissions (clinic_id, role_id);
CREATE INDEX ix_role_permissions_permission_id ON role_permissions (permission_id);
CREATE TABLE user_roles (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  user_id BIGINT NOT NULL,
  role_id BIGINT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  CONSTRAINT uq_user_roles_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_user_roles_user_id_role_id UNIQUE (user_id, role_id),
  CONSTRAINT fk_user_roles_user_id FOREIGN KEY (clinic_id, user_id) REFERENCES users (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_user_roles_role_id FOREIGN KEY (clinic_id, role_id) REFERENCES roles (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_user_roles_clinic_id_user_id ON user_roles (clinic_id, user_id);
CREATE INDEX ix_user_roles_clinic_id_role_id ON user_roles (clinic_id, role_id);
CREATE TABLE login_attempts (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  username VARCHAR(64) NOT NULL,
  ip VARCHAR(45),
  success SMALLINT NOT NULL DEFAULT 0 CHECK (success IN (0,1)),
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
  CONSTRAINT uq_login_attempts_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_login_attempts_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_login_attempts_clinic_id_username_created_at ON login_attempts (clinic_id, username, created_at);
CREATE INDEX ix_login_attempts_ip_created_at ON login_attempts (ip, created_at);
CREATE INDEX ix_login_attempts_clinic_id_created_by ON login_attempts (clinic_id, created_by);
CREATE TABLE password_resets (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  user_id BIGINT NOT NULL,
  token_hash VARCHAR(64) NOT NULL,
  expires_at TIMESTAMP NOT NULL,
  used_at TIMESTAMP,
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
  CONSTRAINT uq_password_resets_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_password_resets_token_hash UNIQUE (token_hash),
  CONSTRAINT fk_password_resets_user_id FOREIGN KEY (clinic_id, user_id) REFERENCES users (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_password_resets_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_password_resets_clinic_id_user_id ON password_resets (clinic_id, user_id);
CREATE INDEX ix_password_resets_clinic_id_created_by ON password_resets (clinic_id, created_by);
CREATE TABLE audit_log (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  user_id BIGINT,
  action VARCHAR(60) NOT NULL,
  entity VARCHAR(40),
  entity_id BIGINT,
  ip VARCHAR(45),
  details TEXT,
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
  CONSTRAINT uq_audit_log_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_audit_log_user_id FOREIGN KEY (clinic_id, user_id) REFERENCES users (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_audit_log_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_audit_log_clinic_id_entity_entity_id ON audit_log (clinic_id, entity, entity_id);
CREATE INDEX ix_audit_log_clinic_id_created_at ON audit_log (clinic_id, created_at);
CREATE INDEX ix_audit_log_clinic_id_user_id ON audit_log (clinic_id, user_id);
CREATE INDEX ix_audit_log_clinic_id_created_by ON audit_log (clinic_id, created_by);
CREATE TABLE species (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  code VARCHAR(40) NOT NULL,
  name_ar VARCHAR(100) NOT NULL,
  name_en VARCHAR(100) NOT NULL,
  sort_order INTEGER NOT NULL DEFAULT 0,
  active SMALLINT NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
  CONSTRAINT uq_species_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_species_clinic_id_code UNIQUE (clinic_id, code),
  CONSTRAINT fk_species_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_species_clinic_id_created_by ON species (clinic_id, created_by);
CREATE TABLE coat_types (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  code VARCHAR(40) NOT NULL,
  name_ar VARCHAR(100) NOT NULL,
  name_en VARCHAR(100) NOT NULL,
  sort_order INTEGER NOT NULL DEFAULT 0,
  active SMALLINT NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
  CONSTRAINT uq_coat_types_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_coat_types_clinic_id_code UNIQUE (clinic_id, code),
  CONSTRAINT fk_coat_types_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_coat_types_clinic_id_created_by ON coat_types (clinic_id, created_by);
CREATE TABLE microchip_registries (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  code VARCHAR(40) NOT NULL,
  name_ar VARCHAR(100) NOT NULL,
  name_en VARCHAR(100) NOT NULL,
  sort_order INTEGER NOT NULL DEFAULT 0,
  active SMALLINT NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
  CONSTRAINT uq_microchip_registries_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_microchip_registries_clinic_id_code UNIQUE (clinic_id, code),
  CONSTRAINT fk_microchip_registries_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_microchip_registries_clinic_id_created_by ON microchip_registries (clinic_id, created_by);
CREATE TABLE body_systems (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  code VARCHAR(40) NOT NULL,
  name_ar VARCHAR(100) NOT NULL,
  name_en VARCHAR(100) NOT NULL,
  sort_order INTEGER NOT NULL DEFAULT 0,
  active SMALLINT NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
  CONSTRAINT uq_body_systems_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_body_systems_clinic_id_code UNIQUE (clinic_id, code),
  CONSTRAINT fk_body_systems_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_body_systems_clinic_id_created_by ON body_systems (clinic_id, created_by);
CREATE TABLE product_categories (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  code VARCHAR(40) NOT NULL,
  name_ar VARCHAR(100) NOT NULL,
  name_en VARCHAR(100) NOT NULL,
  sort_order INTEGER NOT NULL DEFAULT 0,
  active SMALLINT NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
  CONSTRAINT uq_product_categories_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_product_categories_clinic_id_code UNIQUE (clinic_id, code),
  CONSTRAINT fk_product_categories_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_product_categories_clinic_id_created_by ON product_categories (clinic_id, created_by);
CREATE TABLE breeds (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  species_id BIGINT NOT NULL,
  name_ar VARCHAR(100) NOT NULL,
  name_en VARCHAR(100) NOT NULL,
  active SMALLINT NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
  CONSTRAINT uq_breeds_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_breeds_clinic_id_species_id_name_en UNIQUE (clinic_id, species_id, name_en),
  CONSTRAINT fk_breeds_species_id FOREIGN KEY (clinic_id, species_id) REFERENCES species (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_breeds_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_breeds_clinic_id_created_by ON breeds (clinic_id, created_by);
CREATE TABLE owners (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  full_name VARCHAR(255) NOT NULL,
  phone_mobile VARCHAR(20) NOT NULL,
  phone_alt VARCHAR(20),
  email VARCHAR(255),
  address TEXT,
  notes TEXT,
  status VARCHAR(10) NOT NULL DEFAULT 'active' CHECK (status IN ('active','inactive')),
  registered_on DATE NOT NULL DEFAULT ((NOW() AT TIME ZONE 'UTC')::date),
  legacy_code VARCHAR(17),
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
  deleted_at TIMESTAMP,
  CONSTRAINT uq_owners_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_owners_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_owners_clinic_id_phone_mobile ON owners (clinic_id, phone_mobile);
CREATE INDEX ix_owners_clinic_id_full_name ON owners (clinic_id, full_name);
CREATE INDEX ix_owners_clinic_id_status ON owners (clinic_id, status);
CREATE INDEX ix_owners_clinic_id_created_by ON owners (clinic_id, created_by);
CREATE TABLE patients (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  owner_id BIGINT NOT NULL,
  name VARCHAR(100) NOT NULL,
  species_id BIGINT NOT NULL,
  breed_id BIGINT,
  breed_text VARCHAR(100),
  sex VARCHAR(10) NOT NULL DEFAULT 'unknown' CHECK (sex IN ('male','female','unknown')),
  color VARCHAR(60),
  coat_type_id BIGINT,
  birth_date DATE,
  birth_date_approx SMALLINT NOT NULL DEFAULT 0 CHECK (birth_date_approx IN (0,1)),
  microchip_no VARCHAR(20),
  microchip_registry_id BIGINT,
  temperament VARCHAR(100),
  neutered SMALLINT NOT NULL DEFAULT 0 CHECK (neutered IN (0,1)),
  deceased_on DATE,
  notes TEXT,
  legacy_code VARCHAR(17),
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
  deleted_at TIMESTAMP,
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
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  patient_id BIGINT NOT NULL,
  vet_user_id BIGINT,
  visit_at TIMESTAMP NOT NULL,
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
  follow_up_appointment_id BIGINT,
  exam_enc TEXT,
  follow_up_on DATE,
  appointment_id BIGINT,
  key_version INTEGER NOT NULL DEFAULT 1,
  status VARCHAR(10) NOT NULL DEFAULT 'open' CHECK (status IN ('open','closed')),
  closed_at TIMESTAMP,
  legacy_code VARCHAR(17),
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
  CONSTRAINT uq_visits_tenant UNIQUE (clinic_id, id),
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
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  visit_id BIGINT NOT NULL,
  body_system_id BIGINT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  CONSTRAINT uq_visit_systems_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_visit_systems_visit_id_body_system_id UNIQUE (visit_id, body_system_id),
  CONSTRAINT fk_visit_systems_visit_id FOREIGN KEY (clinic_id, visit_id) REFERENCES visits (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_visit_systems_body_system_id FOREIGN KEY (clinic_id, body_system_id) REFERENCES body_systems (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_visit_systems_clinic_id_visit_id ON visit_systems (clinic_id, visit_id);
CREATE INDEX ix_visit_systems_clinic_id_body_system_id ON visit_systems (clinic_id, body_system_id);
CREATE TABLE visit_addenda (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  visit_id BIGINT NOT NULL,
  note_enc TEXT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
  CONSTRAINT uq_visit_addenda_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_visit_addenda_visit_id FOREIGN KEY (clinic_id, visit_id) REFERENCES visits (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_visit_addenda_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_visit_addenda_clinic_id_visit_id ON visit_addenda (clinic_id, visit_id);
CREATE INDEX ix_visit_addenda_clinic_id_created_by ON visit_addenda (clinic_id, created_by);
CREATE TABLE suppliers (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  name VARCHAR(150) NOT NULL,
  phone VARCHAR(20),
  email VARCHAR(255),
  address VARCHAR(255),
  notes TEXT,
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
  deleted_at TIMESTAMP,
  CONSTRAINT uq_suppliers_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_suppliers_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_suppliers_clinic_id_created_by ON suppliers (clinic_id, created_by);
CREATE TABLE products (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  sku VARCHAR(40) NOT NULL,
  name VARCHAR(255) NOT NULL,
  category_id BIGINT,
  default_supplier_id BIGINT,
  unit VARCHAR(20) NOT NULL DEFAULT 'unit',
  sell_price_cents BIGINT NOT NULL DEFAULT 0 CHECK (sell_price_cents >= 0),
  reorder_level INTEGER NOT NULL DEFAULT 0 CHECK (reorder_level >= 0),
  is_drug SMALLINT NOT NULL DEFAULT 0 CHECK (is_drug IN (0,1)),
  active SMALLINT NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
  deleted_at TIMESTAMP,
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
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  product_id BIGINT NOT NULL,
  supplier_id BIGINT,
  batch_no VARCHAR(60),
  received_on DATE NOT NULL DEFAULT ((NOW() AT TIME ZONE 'UTC')::date),
  expires_on DATE,
  qty_received INTEGER NOT NULL CHECK (qty_received > 0),
  cost_cents BIGINT NOT NULL DEFAULT 0 CHECK (cost_cents >= 0),
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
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
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  visit_id BIGINT NOT NULL,
  product_id BIGINT,
  drug_name VARCHAR(255) NOT NULL,
  batch_id BIGINT,
  qty INTEGER NOT NULL DEFAULT 1 CHECK (qty > 0),
  dose VARCHAR(100),
  frequency VARCHAR(100),
  duration VARCHAR(100),
  instructions TEXT,
  route VARCHAR(20),
  injected_in_clinic SMALLINT NOT NULL DEFAULT 0,
  sort_order INTEGER NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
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
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  number INTEGER CHECK (number IS NULL OR number > 0),
  owner_id BIGINT NOT NULL,
  visit_id BIGINT,
  status VARCHAR(10) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','issued','paid','void')),
  subtotal_cents BIGINT NOT NULL DEFAULT 0 CHECK (subtotal_cents >= 0),
  discount_cents BIGINT NOT NULL DEFAULT 0 CHECK (discount_cents >= 0),
  tax_cents BIGINT NOT NULL DEFAULT 0 CHECK (tax_cents >= 0),
  total_cents BIGINT NOT NULL DEFAULT 0 CHECK (total_cents >= 0),
  issued_at TIMESTAMP,
  voided_at TIMESTAMP,
  void_reason TEXT,
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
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
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  invoice_id BIGINT NOT NULL,
  product_id BIGINT,
  description VARCHAR(255) NOT NULL,
  qty INTEGER NOT NULL DEFAULT 1 CHECK (qty > 0),
  unit_price_cents BIGINT NOT NULL CHECK (unit_price_cents >= 0),
  line_total_cents BIGINT NOT NULL CHECK (line_total_cents >= 0),
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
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
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  invoice_id BIGINT NOT NULL,
  amount_cents BIGINT NOT NULL CHECK (amount_cents > 0),
  method VARCHAR(10) NOT NULL CHECK (method IN ('cash','card','transfer')),
  paid_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  note VARCHAR(255),
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
  CONSTRAINT uq_payments_tenant UNIQUE (clinic_id, id),
  CONSTRAINT fk_payments_invoice_id FOREIGN KEY (clinic_id, invoice_id) REFERENCES invoices (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_payments_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_payments_clinic_id_invoice_id ON payments (clinic_id, invoice_id);
CREATE INDEX ix_payments_clinic_id_created_by ON payments (clinic_id, created_by);
CREATE TABLE stock_movements (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  product_id BIGINT NOT NULL,
  batch_id BIGINT,
  qty_delta INTEGER NOT NULL CHECK (qty_delta <> 0),
  reason VARCHAR(10) NOT NULL CHECK (reason IN ('receive','dispense','adjust','expire','return')),
  visit_id BIGINT,
  invoice_id BIGINT,
  note VARCHAR(255),
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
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
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  owner_id BIGINT NOT NULL,
  patient_id BIGINT,
  vet_user_id BIGINT,
  starts_at TIMESTAMP NOT NULL,
  duration_min INTEGER NOT NULL DEFAULT 30 CHECK (duration_min > 0),
  reason VARCHAR(255),
  status VARCHAR(10) NOT NULL DEFAULT 'booked' CHECK (status IN ('booked','arrived','done','cancelled','no_show')),
  reminder_sent_at TIMESTAMP,
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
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
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  patient_id BIGINT NOT NULL,
  visit_id BIGINT,
  vaccine_name VARCHAR(150) NOT NULL,
  product_id BIGINT,
  batch_id BIGINT,
  given_on DATE NOT NULL,
  next_due_on DATE,
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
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
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  patient_id BIGINT NOT NULL,
  vaccination_id BIGINT,
  vaccine_name VARCHAR(150) NOT NULL,
  due_on DATE NOT NULL,
  contacted_by BIGINT NOT NULL,
  contacted_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  outcome VARCHAR(20) NOT NULL,
  note VARCHAR(500),
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  CONSTRAINT uq_vaccination_followups_tenant UNIQUE (clinic_id, id),
  CONSTRAINT ck_vaccination_followups_outcome CHECK (outcome IN ('booked','refused','no_answer')),
  CONSTRAINT fk_vaccination_followups_patient_id FOREIGN KEY (clinic_id, patient_id) REFERENCES patients (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_vaccination_followups_vaccination_id FOREIGN KEY (clinic_id, vaccination_id) REFERENCES vaccinations (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_vaccination_followups_contacted_by FOREIGN KEY (clinic_id, contacted_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_vaccination_followups_patient ON vaccination_followups (clinic_id, patient_id);

CREATE TABLE schema_migrations (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  version VARCHAR(100) NOT NULL,
  checksum VARCHAR(64) NOT NULL,
  applied_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  CONSTRAINT uq_schema_migrations_version UNIQUE (version)
);
CREATE TABLE notification_reads (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  user_id BIGINT NOT NULL,
  notif_key VARCHAR(120) NOT NULL,
  read_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  CONSTRAINT uq_notification_reads UNIQUE (clinic_id, user_id, notif_key),
  CONSTRAINT fk_notification_reads_user FOREIGN KEY (clinic_id, user_id) REFERENCES users (clinic_id, id) ON DELETE CASCADE
);
CREATE INDEX ix_notification_reads_user ON notification_reads (clinic_id, user_id);
-- الفحص مربوط بالموعد: القيد هنا لأن جدول appointments بيتعمل بعد visits في الملف ده.
ALTER TABLE visits ADD CONSTRAINT fk_visits_appointment_id FOREIGN KEY (clinic_id, appointment_id) REFERENCES appointments (clinic_id, id) ON DELETE RESTRICT;

-- 0008: الفحص الكامل — العلامات الحيوية، حقول زيادة حسب النوع، حقن العيادة، والمرفقات.
CREATE TABLE species_exam_fields (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  species_code VARCHAR(30) NOT NULL,
  code VARCHAR(40) NOT NULL,
  label_ar VARCHAR(100) NOT NULL,
  kind VARCHAR(10) NOT NULL DEFAULT 'text',
  unit VARCHAR(20),
  options VARCHAR(255),
  sort_order INTEGER NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  CONSTRAINT uq_species_exam_fields_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_species_exam_fields_code UNIQUE (clinic_id, species_code, code),
  CONSTRAINT ck_species_exam_fields_kind CHECK (kind IN ('text','number','select'))
);
CREATE INDEX ix_species_exam_fields_lookup ON species_exam_fields (clinic_id, species_code, sort_order);
CREATE TABLE visit_attachments (
  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  clinic_id BIGINT NOT NULL,
  visit_id BIGINT NOT NULL,
  kind VARCHAR(20) NOT NULL DEFAULT 'photo',
  filename VARCHAR(255) NOT NULL,
  mime VARCHAR(100) NOT NULL,
  byte_size BIGINT NOT NULL,
  sha256 VARCHAR(64) NOT NULL,
  storage_key VARCHAR(160) NOT NULL,
  note VARCHAR(255),
  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
  created_by BIGINT,
  CONSTRAINT uq_visit_attachments_tenant UNIQUE (clinic_id, id),
  CONSTRAINT uq_visit_attachments_storage_key UNIQUE (storage_key),
  CONSTRAINT ck_visit_attachments_kind CHECK (kind IN ('xray','photo','doc')),
  CONSTRAINT ck_visit_attachments_size CHECK (byte_size > 0),
  CONSTRAINT fk_visit_attachments_visit_id FOREIGN KEY (clinic_id, visit_id) REFERENCES visits (clinic_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_visit_attachments_created_by FOREIGN KEY (clinic_id, created_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT
);
CREATE INDEX ix_visit_attachments_clinic_id_visit_id ON visit_attachments (clinic_id, visit_id);
CREATE INDEX ix_visit_attachments_clinic_id_created_by ON visit_attachments (clinic_id, created_by);
SQL;

const SQL_SEED = <<<'SQL'
-- Reference + role seed, same for all engines. The first admin user is created by install.php (password hash), not here.
INSERT INTO clinics (slug, name) VALUES ('main', 'My Clinic');
INSERT INTO settings (clinic_id, setting_key, setting_value) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'invoice_next_number', '1');
INSERT INTO settings (clinic_id, setting_key, setting_value) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'session_idle_minutes', '30');
INSERT INTO settings (clinic_id, setting_key, setting_value) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'session_absolute_hours', '12');
INSERT INTO settings (clinic_id, setting_key, setting_value) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'prescription_footer', '');
INSERT INTO settings (clinic_id, setting_key, setting_value) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'invoice_footer', '');
INSERT INTO settings (clinic_id, setting_key, setting_value) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'low_stock_alerts', '1');
INSERT INTO species (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'dog', 'كلب', 'Dog', 10);
INSERT INTO species (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'cat', 'قط', 'Cat', 20);
INSERT INTO species (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'bird', 'طائر', 'Bird', 30);
INSERT INTO species (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'rabbit', 'أرنب', 'Rabbit', 40);
INSERT INTO species (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'horse', 'حصان', 'Horse', 50);
INSERT INTO species (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'donkey', 'حمار', 'Donkey', 60);
INSERT INTO species (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'camel', 'جمل', 'Camel', 70);
INSERT INTO species (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'cattle', 'ماشية', 'Cattle', 80);
INSERT INTO species (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'sheep', 'أغنام', 'Sheep', 90);
INSERT INTO species (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'goat', 'ماعز', 'Goat', 100);
INSERT INTO species (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'rodent', 'قوارض', 'Rodent', 110);
INSERT INTO species (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'reptile', 'زواحف', 'Reptile', 120);
INSERT INTO species (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'other', 'أخرى', 'Other', 130);
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'dog'), 'بلدي / مخلوط', 'Mixed / Baladi');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'dog'), 'جيرمن شيبرد', 'German Shepherd');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'dog'), 'جولدن ريتريفر', 'Golden Retriever');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'dog'), 'لابرادور', 'Labrador Retriever');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'dog'), 'هاسكي', 'Siberian Husky');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'dog'), 'روت وايلر', 'Rottweiler');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'dog'), 'بيتبول', 'Pit Bull');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'dog'), 'بودل', 'Poodle');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'dog'), 'بوميرانيان', 'Pomeranian');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'dog'), 'شيتزو', 'Shih Tzu');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'dog'), 'شيواوا', 'Chihuahua');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'dog'), 'بولدوج', 'Bulldog');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'dog'), 'بيجل', 'Beagle');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'dog'), 'كوكر سبانيل', 'Cocker Spaniel');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'dog'), 'دوبرمان', 'Doberman');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'dog'), 'مالينوا', 'Belgian Malinois');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'dog'), 'جريت دين', 'Great Dane');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'cat'), 'بلدي / مخلوط', 'Domestic / Baladi');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'cat'), 'شيرازي', 'Persian');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'cat'), 'سيامي', 'Siamese');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'cat'), 'بريتش شورت هير', 'British Shorthair');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'cat'), 'سكوتش فولد', 'Scottish Fold');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'cat'), 'مين كون', 'Maine Coon');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'cat'), 'راج دول', 'Ragdoll');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'cat'), 'بنغال', 'Bengal');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'cat'), 'هيمالايا', 'Himalayan');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'cat'), 'أنجورا', 'Turkish Angora');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'cat'), 'سفينكس', 'Sphynx');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'bird'), 'ببغاء بادجي', 'Budgerigar');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'bird'), 'كوكتيل', 'Cockatiel');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'bird'), 'كناري', 'Canary');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'bird'), 'ببغاء رمادي أفريقي', 'African Grey');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'bird'), 'لاف بيرد', 'Lovebird');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'bird'), 'حمام', 'Pigeon');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'rabbit'), 'بلدي / مخلوط', 'Mixed / Baladi');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'rabbit'), 'هولاند لوب', 'Holland Lop');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'rabbit'), 'ليون هيد', 'Lionhead');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'rabbit'), 'نذرلاند دورف', 'Netherland Dwarf');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'horse'), 'عربي أصيل', 'Arabian');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'horse'), 'ثوروبريد', 'Thoroughbred');
INSERT INTO breeds (clinic_id, species_id, name_ar, name_en) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM species WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'horse'), 'بلدي', 'Baladi');
INSERT INTO coat_types (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'short', 'قصير', 'Short', 10);
INSERT INTO coat_types (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'medium', 'متوسط', 'Medium', 20);
INSERT INTO coat_types (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'long', 'طويل', 'Long', 30);
INSERT INTO coat_types (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'curly', 'مجعد', 'Curly', 40);
INSERT INTO coat_types (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'wire', 'سلكي', 'Wire', 50);
INSERT INTO coat_types (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'double', 'مزدوج', 'Double coat', 60);
INSERT INTO coat_types (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'hairless', 'بلا شعر', 'Hairless', 70);
INSERT INTO microchip_registries (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'avid', 'AVID', 'AVID', 10);
INSERT INTO microchip_registries (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'homeagain', 'HomeAgain', 'HomeAgain', 20);
INSERT INTO microchip_registries (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'petlink', 'PetLink', 'PetLink', 30);
INSERT INTO microchip_registries (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'mids', 'Microchip ID Systems', 'Microchip ID Systems', 40);
INSERT INTO microchip_registries (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'other', 'أخرى', 'Other', 50);
INSERT INTO microchip_registries (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'unknown', 'غير معروف', 'Unknown', 60);
INSERT INTO body_systems (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'skin', 'الجلد', 'Skin', 10);
INSERT INTO body_systems (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'git', 'الجهاز الهضمي', 'GIT', 20);
INSERT INTO body_systems (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'cns', 'الجهاز العصبي', 'CNS', 30);
INSERT INTO body_systems (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'behavior', 'السلوك', 'Behavior', 40);
INSERT INTO body_systems (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'bone', 'العظام', 'Bone', 50);
INSERT INTO body_systems (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'teeth', 'الأسنان', 'Teeth', 60);
INSERT INTO body_systems (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'eye', 'العين', 'Eye', 70);
INSERT INTO body_systems (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'ear', 'الأذن', 'Ear', 80);
INSERT INTO species_exam_fields (clinic_id, species_code, code, label_ar, kind, unit, options, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'bird', 'feathers', 'حالة الريش', 'select', NULL, 'طبيعي,تالف,منتوف', 10);
INSERT INTO species_exam_fields (clinic_id, species_code, code, label_ar, kind, unit, options, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'bird', 'resp_sound', 'أصوات التنفس', 'select', NULL, 'طبيعية,صفير,خرخرة', 20);
INSERT INTO species_exam_fields (clinic_id, species_code, code, label_ar, kind, unit, options, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'bird', 'crop', 'الحوصلة', 'text', NULL, NULL, 30);
INSERT INTO species_exam_fields (clinic_id, species_code, code, label_ar, kind, unit, options, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'bird', 'egg_note', 'إنتاج البيض', 'text', NULL, NULL, 40);
INSERT INTO species_exam_fields (clinic_id, species_code, code, label_ar, kind, unit, options, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'rabbit', 'dental', 'حالة الأسنان', 'select', NULL, 'طبيعية,زائدة,تسوس', 10);
INSERT INTO species_exam_fields (clinic_id, species_code, code, label_ar, kind, unit, options, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'rabbit', 'droppings', 'الفضلات', 'select', NULL, 'طبيعية,قليلة,إسهال', 20);
INSERT INTO species_exam_fields (clinic_id, species_code, code, label_ar, kind, unit, options, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'dog', 'dental', 'حالة الأسنان', 'select', NULL, 'سليمة,جير,تسوس,التهاب لثة', 10);
INSERT INTO species_exam_fields (clinic_id, species_code, code, label_ar, kind, unit, options, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'cat', 'dental', 'حالة الأسنان', 'select', NULL, 'سليمة,جير,تسوس,التهاب لثة', 10);
INSERT INTO species_exam_fields (clinic_id, species_code, code, label_ar, kind, unit, options, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'horse', 'hoof', 'الحوافر', 'select', NULL, 'سليمة,تشقق,التهاب', 10);
INSERT INTO species_exam_fields (clinic_id, species_code, code, label_ar, kind, unit, options, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'horse', 'gait', 'المشية', 'select', NULL, 'طبيعية,عرج', 20);
INSERT INTO species_exam_fields (clinic_id, species_code, code, label_ar, kind, unit, options, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'donkey', 'hoof', 'الحوافر', 'select', NULL, 'سليمة,تشقق,التهاب', 10);
INSERT INTO species_exam_fields (clinic_id, species_code, code, label_ar, kind, unit, options, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'donkey', 'gait', 'المشية', 'select', NULL, 'طبيعية,عرج', 20);
INSERT INTO species_exam_fields (clinic_id, species_code, code, label_ar, kind, unit, options, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'camel', 'hoof', 'الحوافر', 'select', NULL, 'سليمة,تشقق,التهاب', 10);
INSERT INTO species_exam_fields (clinic_id, species_code, code, label_ar, kind, unit, options, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'camel', 'gait', 'المشية', 'select', NULL, 'طبيعية,عرج', 20);
INSERT INTO species_exam_fields (clinic_id, species_code, code, label_ar, kind, unit, options, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'cattle', 'rumen', 'حركة الكرش', 'select', NULL, 'طبيعية,ضعيفة,متوقفة', 10);
INSERT INTO species_exam_fields (clinic_id, species_code, code, label_ar, kind, unit, options, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'cattle', 'hoof', 'الحوافر', 'select', NULL, 'سليمة,تشقق,التهاب', 20);
INSERT INTO species_exam_fields (clinic_id, species_code, code, label_ar, kind, unit, options, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'sheep', 'rumen', 'حركة الكرش', 'select', NULL, 'طبيعية,ضعيفة,متوقفة', 10);
INSERT INTO species_exam_fields (clinic_id, species_code, code, label_ar, kind, unit, options, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'sheep', 'hoof', 'الحوافر', 'select', NULL, 'سليمة,تشقق,التهاب', 20);
INSERT INTO species_exam_fields (clinic_id, species_code, code, label_ar, kind, unit, options, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'goat', 'rumen', 'حركة الكرش', 'select', NULL, 'طبيعية,ضعيفة,متوقفة', 10);
INSERT INTO species_exam_fields (clinic_id, species_code, code, label_ar, kind, unit, options, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'goat', 'hoof', 'الحوافر', 'select', NULL, 'سليمة,تشقق,التهاب', 20);
INSERT INTO product_categories (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'medication', 'أدوية', 'Medication', 10);
INSERT INTO product_categories (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'vaccine', 'تطعيمات', 'Vaccine', 20);
INSERT INTO product_categories (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'food', 'أغذية', 'Food', 30);
INSERT INTO product_categories (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'supplies', 'مستلزمات', 'Supplies', 40);
INSERT INTO product_categories (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'lab', 'تحاليل', 'Lab test', 50);
INSERT INTO product_categories (clinic_id, code, name_ar, name_en, sort_order) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'service', 'خدمات', 'Service', 60);
INSERT INTO permissions (code, description_en, description_ar) VALUES ('owner.read', 'View owners', 'عرض العملاء');
INSERT INTO permissions (code, description_en, description_ar) VALUES ('owner.write', 'Create/edit owners', 'إضافة وتعديل العملاء');
INSERT INTO permissions (code, description_en, description_ar) VALUES ('patient.read', 'View patients', 'عرض الحيوانات');
INSERT INTO permissions (code, description_en, description_ar) VALUES ('patient.write', 'Create/edit patients', 'إضافة وتعديل الحيوانات');
INSERT INTO permissions (code, description_en, description_ar) VALUES ('visit.read', 'View visit list (no clinical text)', 'عرض قائمة الفحوصات بدون النص الطبي');
INSERT INTO permissions (code, description_en, description_ar) VALUES ('visit.read_clinical', 'View clinical notes', 'عرض الملاحظات الطبية');
INSERT INTO permissions (code, description_en, description_ar) VALUES ('visit.write', 'Create/edit open visits', 'إنشاء وتعديل الفحوصات المفتوحة');
INSERT INTO permissions (code, description_en, description_ar) VALUES ('visit.close', 'Close a visit and add addenda', 'إغلاق الفحص وإضافة تعديلات لاحقة');
INSERT INTO permissions (code, description_en, description_ar) VALUES ('visit.read_all', 'View every doctor''s clinical notes', 'عرض الفحوصات لكل الأطباء');
INSERT INTO permissions (code, description_en, description_ar) VALUES ('vaccination.write', 'Record vaccinations', 'تسجيل التطعيمات');
INSERT INTO permissions (code, description_en, description_ar) VALUES ('appointment.read', 'View appointments', 'عرض المواعيد');
INSERT INTO permissions (code, description_en, description_ar) VALUES ('appointment.write', 'Create/edit appointments', 'إدارة المواعيد');
INSERT INTO permissions (code, description_en, description_ar) VALUES ('appointment.read_all', 'View every doctor''s appointments', 'عرض مواعيد كل الأطباء');
INSERT INTO permissions (code, description_en, description_ar) VALUES ('invoice.read', 'View invoices', 'عرض الفواتير');
INSERT INTO permissions (code, description_en, description_ar) VALUES ('invoice.create', 'Create and issue invoices', 'إنشاء وإصدار الفواتير');
INSERT INTO permissions (code, description_en, description_ar) VALUES ('invoice.void', 'Void an issued invoice', 'إلغاء فاتورة صادرة');
INSERT INTO permissions (code, description_en, description_ar) VALUES ('payment.write', 'Record payments', 'تسجيل المدفوعات');
INSERT INTO permissions (code, description_en, description_ar) VALUES ('stock.read', 'View stock', 'عرض المخزون');
INSERT INTO permissions (code, description_en, description_ar) VALUES ('stock.manage', 'Manage products, suppliers, stock', 'إدارة الأصناف والموردين والمخزون');
INSERT INTO permissions (code, description_en, description_ar) VALUES ('lookup.manage', 'Manage breeds and reference lists', 'إدارة القوائم المرجعية');
INSERT INTO permissions (code, description_en, description_ar) VALUES ('report.view', 'View reports', 'عرض التقارير');
INSERT INTO permissions (code, description_en, description_ar) VALUES ('user.manage', 'Manage users and roles', 'إدارة المستخدمين والأدوار');
INSERT INTO permissions (code, description_en, description_ar) VALUES ('settings.manage', 'Manage clinic settings', 'إدارة إعدادات العيادة');
INSERT INTO permissions (code, description_en, description_ar) VALUES ('audit.view', 'View audit log', 'عرض سجل التدقيق');
INSERT INTO roles (clinic_id, code, name_en, name_ar) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'admin', 'Admin', 'مدير النظام');
INSERT INTO roles (clinic_id, code, name_en, name_ar) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'manager', 'Manager', 'مدير');
INSERT INTO roles (clinic_id, code, name_en, name_ar) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'veterinarian', 'Veterinarian', 'طبيب بيطري');
INSERT INTO roles (clinic_id, code, name_en, name_ar) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'receptionist', 'Receptionist', 'موظف استقبال');
INSERT INTO roles (clinic_id, code, name_en, name_ar) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'cashier', 'Cashier / Accountant', 'محاسب / كاشير');
INSERT INTO roles (clinic_id, code, name_en, name_ar) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), 'readonly', 'Read-only', 'قراءة فقط');
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'owner.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'owner.write'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'patient.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'patient.write'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'visit.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'visit.read_clinical'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'visit.write'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'visit.close'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'visit.read_all'));

INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'vaccination.write'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'appointment.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'appointment.write'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'appointment.read_all'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'invoice.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'invoice.create'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'invoice.void'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'payment.write'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'stock.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'stock.manage'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'lookup.manage'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'report.view'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'user.manage'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'settings.manage'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'admin'), (SELECT id FROM permissions WHERE code = 'audit.view'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'manager'), (SELECT id FROM permissions WHERE code = 'owner.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'manager'), (SELECT id FROM permissions WHERE code = 'owner.write'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'manager'), (SELECT id FROM permissions WHERE code = 'patient.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'manager'), (SELECT id FROM permissions WHERE code = 'patient.write'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'manager'), (SELECT id FROM permissions WHERE code = 'visit.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'manager'), (SELECT id FROM permissions WHERE code = 'visit.read_clinical'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'manager'), (SELECT id FROM permissions WHERE code = 'visit.write'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'manager'), (SELECT id FROM permissions WHERE code = 'visit.close'));

INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'manager'), (SELECT id FROM permissions WHERE code = 'vaccination.write'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'manager'), (SELECT id FROM permissions WHERE code = 'appointment.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'manager'), (SELECT id FROM permissions WHERE code = 'appointment.write'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'manager'), (SELECT id FROM permissions WHERE code = 'appointment.read_all'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'manager'), (SELECT id FROM permissions WHERE code = 'invoice.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'manager'), (SELECT id FROM permissions WHERE code = 'invoice.create'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'manager'), (SELECT id FROM permissions WHERE code = 'invoice.void'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'manager'), (SELECT id FROM permissions WHERE code = 'payment.write'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'manager'), (SELECT id FROM permissions WHERE code = 'stock.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'manager'), (SELECT id FROM permissions WHERE code = 'stock.manage'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'manager'), (SELECT id FROM permissions WHERE code = 'lookup.manage'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'manager'), (SELECT id FROM permissions WHERE code = 'report.view'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'veterinarian'), (SELECT id FROM permissions WHERE code = 'owner.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'veterinarian'), (SELECT id FROM permissions WHERE code = 'patient.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'veterinarian'), (SELECT id FROM permissions WHERE code = 'patient.write'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'veterinarian'), (SELECT id FROM permissions WHERE code = 'visit.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'veterinarian'), (SELECT id FROM permissions WHERE code = 'visit.read_clinical'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'veterinarian'), (SELECT id FROM permissions WHERE code = 'visit.write'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'veterinarian'), (SELECT id FROM permissions WHERE code = 'visit.close'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'veterinarian'), (SELECT id FROM permissions WHERE code = 'vaccination.write'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'veterinarian'), (SELECT id FROM permissions WHERE code = 'appointment.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'veterinarian'), (SELECT id FROM permissions WHERE code = 'appointment.write'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'veterinarian'), (SELECT id FROM permissions WHERE code = 'invoice.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'veterinarian'), (SELECT id FROM permissions WHERE code = 'stock.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'receptionist'), (SELECT id FROM permissions WHERE code = 'owner.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'receptionist'), (SELECT id FROM permissions WHERE code = 'owner.write'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'receptionist'), (SELECT id FROM permissions WHERE code = 'patient.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'receptionist'), (SELECT id FROM permissions WHERE code = 'patient.write'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'receptionist'), (SELECT id FROM permissions WHERE code = 'visit.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'receptionist'), (SELECT id FROM permissions WHERE code = 'appointment.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'receptionist'), (SELECT id FROM permissions WHERE code = 'appointment.write'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'receptionist'), (SELECT id FROM permissions WHERE code = 'invoice.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'cashier'), (SELECT id FROM permissions WHERE code = 'owner.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'cashier'), (SELECT id FROM permissions WHERE code = 'patient.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'cashier'), (SELECT id FROM permissions WHERE code = 'visit.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'cashier'), (SELECT id FROM permissions WHERE code = 'appointment.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'cashier'), (SELECT id FROM permissions WHERE code = 'invoice.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'cashier'), (SELECT id FROM permissions WHERE code = 'invoice.create'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'cashier'), (SELECT id FROM permissions WHERE code = 'payment.write'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'cashier'), (SELECT id FROM permissions WHERE code = 'stock.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'cashier'), (SELECT id FROM permissions WHERE code = 'report.view'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'readonly'), (SELECT id FROM permissions WHERE code = 'owner.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'readonly'), (SELECT id FROM permissions WHERE code = 'patient.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'readonly'), (SELECT id FROM permissions WHERE code = 'visit.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'readonly'), (SELECT id FROM permissions WHERE code = 'appointment.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'readonly'), (SELECT id FROM permissions WHERE code = 'invoice.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'readonly'), (SELECT id FROM permissions WHERE code = 'stock.read'));
INSERT INTO role_permissions (clinic_id, role_id, permission_id) VALUES ((SELECT id FROM clinics WHERE slug = 'main'), (SELECT id FROM roles WHERE clinic_id = (SELECT id FROM clinics WHERE slug = 'main') AND code = 'readonly'), (SELECT id FROM permissions WHERE code = 'report.view'));
SQL;

const HTACCESS_DENY = <<<'TXT'
# Deny all web access to this folder (second layer; the folder should also be outside the web root).
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    Order allow,deny
    Deny from all
</IfModule>

TXT;

const HTACCESS_PUBLIC = <<<'TXT'
# Front controller. Works at the domain root and in a subdirectory (no RewriteBase needed).
Options -Indexes -MultiViews
DirectoryIndex index.php

<FilesMatch "\.(db|sqlite3?|db3|sql|bak)(-wal|-shm|-journal)?$|^\.">
    <IfModule mod_authz_core.c>
        Require all denied
    </IfModule>
    <IfModule !mod_authz_core.c>
        Order allow,deny
        Deny from all
    </IfModule>
</FilesMatch>

<IfModule mod_rewrite.c>
    RewriteEngine On
    # Hidden files and database-like files: never served (allow /.well-known/).
    RewriteRule (^|/)\.(?!well-known/) - [F,L]
    RewriteRule \.(db|sqlite3?|db3|sql|bak)(-wal|-shm|-journal)?$ - [F,L]
    # Only index.php may execute as PHP from here.
    RewriteRule ^(?!index\.php$).*\.php$ - [F,L]
    # Real files (css, js, images) are served as is.
    RewriteCond %{REQUEST_FILENAME} -f [OR]
    RewriteCond %{REQUEST_FILENAME} -d
    RewriteRule ^ - [L]
    # Everything else goes to the router.
    RewriteRule ^ index.php [L,QSA]
</IfModule>

TXT;

const HTACCESS_ROOT_FALLBACK = <<<'TXT'
# FALLBACK ONLY: for hosts that do not allow anything above public_html.
# Everything is sent to public/. Private folders also carry their own deny rules.
Options -Indexes
<FilesMatch "\.(db|sqlite3?|db3|sql|bak)(-wal|-shm|-journal)?$|^\.">
    <IfModule mod_authz_core.c>
        Require all denied
    </IfModule>
    <IfModule !mod_authz_core.c>
        Order allow,deny
        Deny from all
    </IfModule>
</FilesMatch>
<IfModule mod_rewrite.c>
    RewriteEngine On
    RewriteRule ^$ public/ [L]
    RewriteRule ^(?!public/).* public/$0 [L]
</IfModule>

TXT;

const NGINX_EXAMPLE = <<<'TXT'
# nginx server block (secondary target). Document root is the public/ folder only.
server {
    listen 80;
    server_name clinic.example.com;
    root /var/www/clinic/public;
    index index.php;

    location ~* \.(db|sqlite3?|db3|sql|bak)(-wal|-shm|-journal)?$ { return 404; }
    location ~ /\.(?!well-known) { return 404; }

    location / { try_files $uri /index.php$is_args$args; }

    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
    }
    location ~ \.php$ { return 404; }
}
# Installed in a subdirectory (for example /clinic/)? Not tested. Prefer a dedicated
# server_name or port; an alias + try_files combination is easy to get wrong.

TXT;

// ---------------------------------------------------------------- helpers

class InstallError extends RuntimeException
{
}

function fail(string $m): never
{
    throw new InstallError($m);
}

function out(string $m = ''): void
{
    echo $m . "\n";
}

function ask(string $q, ?string $default = null, bool $hidden = false): string
{
    echo $q . ($default !== null ? " [$default]" : '') . ': ';
    $tty = $hidden && DIRECTORY_SEPARATOR === '/';
    if ($tty) {
        system('stty -echo 2>/dev/null');
    }
    $v = fgets(STDIN);
    if ($tty) {
        system('stty echo 2>/dev/null');
        echo "\n";
    }
    if ($v === false) {
        fail('No input available. Pass the options on the command line (see --help).');
    }
    $v = trim($v);
    return $v === '' && $default !== null ? $default : $v;
}

/** Character count for UTF-8 text (strlen counts bytes, which is wrong for Arabic). */
function ulen(string $s): int
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($s, 'UTF-8');
    }
    $n = preg_match_all('/./su', $s);
    return $n === false ? strlen($s) : $n;
}

function sqlStatements(string $sql): array
{
    $keep = [];
    foreach (preg_split('/\r\n|\n|\r/', $sql) as $line) {
        if (!str_starts_with($line, '--')) {
            $keep[] = $line;
        }
    }
    $out = [];
    foreach (explode(";\n", implode("\n", $keep) . "\n") as $s) {
        $s = trim($s);
        if ($s !== '') {
            $out[] = $s;
        }
    }
    return $out;
}

function realpathLoose(string $p): string
{
    $p = rtrim($p, '/\\');
    $tail = [];
    while ($p !== '' && !file_exists($p)) {
        array_unshift($tail, basename($p));
        $parent = dirname($p);
        if ($parent === $p) {
            break;
        }
        $p = $parent;
    }
    $r = realpath($p) ?: $p;
    return $tail ? $r . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $tail) : $r;
}

function insideDocroot(string $target, array $webroots): ?string
{
    $real = realpathLoose($target);
    foreach ($webroots as $w) {
        $rw = realpath($w);
        if ($rw !== false && ($real === $rw || str_starts_with($real, $rw . DIRECTORY_SEPARATOR))) {
            return "it is inside the web root $rw";
        }
    }
    foreach (preg_split('~[\\\\/]+~', $real) as $part) {
        if (in_array(strtolower($part), DOCROOT_NAMES, true)) {
            return "its path contains a '$part' folder, which is normally a web root";
        }
    }
    return null;
}

function writeIfMissing(string $path, string $content, int $mode = 0644): string
{
    if (file_exists($path)) {
        return "kept   $path";
    }
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        fail("Cannot create $dir");
    }
    if (file_put_contents($path, $content) === false) {
        fail("Cannot write $path");
    }
    @chmod($path, $mode);
    return "wrote  $path";
}

function validName(string $v, string $what, int $max = 32): string
{
    if (!preg_match('/^[A-Za-z0-9_]{1,' . $max . '}$/', $v)) {
        fail("$what must be 1-$max characters: letters, digits, underscore.");
    }
    return $v;
}

function randomPassword(): string
{
    return rtrim(strtr(base64_encode(random_bytes(30)), '+/', '-_'), '=');
}

function deployFiles(string $root, bool $fallback): array
{
    $log = [];
    $log[] = writeIfMissing("$root/public/.htaccess", HTACCESS_PUBLIC);
    foreach (PRIVATE_DIRS as $d) {
        if (in_array($d, ['config', 'storage', 'deploy'], true) || is_dir("$root/$d")) {
            $log[] = writeIfMissing("$root/$d/.htaccess", HTACCESS_DENY);
        }
    }
    $log[] = writeIfMissing("$root/deploy/nginx.conf.example", NGINX_EXAMPLE);
    $log[] = writeIfMissing("$root/deploy/apache-public.htaccess.example", HTACCESS_PUBLIC);
    if ($fallback) {
        $log[] = writeIfMissing("$root/.htaccess", HTACCESS_ROOT_FALLBACK);
    }
    return $log;
}

function grantsFor(string $table): string
{
    if (in_array($table, READ_ONLY, true)) {
        return 'SELECT';
    }
    if (in_array($table, APPEND_ONLY, true)) {
        return 'SELECT, INSERT';
    }
    if ($table === 'login_attempts') {
        return 'SELECT, INSERT, DELETE';
    }
    return 'SELECT, INSERT, UPDATE, DELETE';
}

// ---------------------------------------------------------------- core (used by CLI and web)

function inst_default_root(): string
{
    $d = str_replace('\\', '/', __DIR__);
    return basename($d) === 'public' ? dirname($d) : $d;
}

function inst_lock_path(string $root): string
{
    return $root . '/config/installed.lock';
}

function inst_locked(string $root): bool
{
    return is_file(inst_lock_path($root)) || is_file($root . '/config/database.php');
}

function inst_checks(string $root): array
{
    $c = [];
    $add = function (string $n, string $lvl, string $d) use (&$c) {
        $c[] = [$n, $lvl, $d];
    };
    $add('PHP', PHP_VERSION_ID >= 80200 ? 'ok' : 'fail', PHP_VERSION . (PHP_VERSION_ID >= 80200 ? '' : ' (8.2 or newer required)'));
    $add('pdo', extension_loaded('pdo') ? 'ok' : 'fail', extension_loaded('pdo') ? 'loaded' : 'missing');
    $drv = 0;
    foreach (['pdo_mysql', 'pdo_sqlite', 'pdo_pgsql'] as $e) {
        $has = extension_loaded($e);
        $drv += $has ? 1 : 0;
        $add($e, $has ? 'ok' : 'warn', $has ? 'loaded' : 'not loaded (only needed if you pick that engine)');
    }
    if ($drv === 0) {
        $add('database driver', 'fail', 'no pdo_mysql, pdo_sqlite or pdo_pgsql: ask the host to enable one');
    }
    if (function_exists('apache_get_modules')) {
        $has = in_array('mod_rewrite', apache_get_modules(), true);
        $add('mod_rewrite', $has ? 'ok' : 'fail', $has ? 'enabled' : 'not enabled: the router needs it');
    } else {
        $add('mod_rewrite', 'warn', 'cannot be detected on this PHP SAPI (' . PHP_SAPI . '); test with the curl checks in the guide');
    }
    $add('web server', 'ok', (string)($_SERVER['SERVER_SOFTWARE'] ?? ('PHP ' . PHP_SAPI)));
    $add('password hashing', 'ok', defined('PASSWORD_ARGON2ID') ? 'Argon2id' : 'bcrypt (Argon2id not available in this PHP)');
    $add('project root', is_dir($root) ? 'ok' : 'fail', $root);
    foreach (['config', 'storage', 'deploy', 'public'] as $d) {
        $p = "$root/$d";
        $ok = is_dir($p) ? is_writable($p) : is_writable($root);
        $add("write access: $d/", $ok ? 'ok' : ($d === 'public' ? 'warn' : 'fail'), $ok ? (is_dir($p) ? 'writable' : 'will be created') : 'not writable by PHP');
    }
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    if (PHP_SAPI !== 'cli') {
        $add('HTTPS', $https ? 'ok' : 'warn', $https ? 'yes' : 'no: the admin password would travel unencrypted. Use HTTPS or install from the CLI.');
    }
    return $c;
}

function inst_checks_ok(array $checks): bool
{
    foreach ($checks as $c) {
        if ($c[1] === 'fail') {
            return false;
        }
    }
    return true;
}

/** Validate and normalise connection input. Never trusts the caller. */
function inst_normalise(array $in): array
{
    $d = strtolower((string)($in['driver'] ?? 'mysql'));
    if (!in_array($d, ['mysql', 'sqlite', 'pgsql'], true)) {
        fail('Unknown engine.');
    }
    if (!extension_loaded('pdo') || !extension_loaded('pdo_' . $d)) {
        fail("The PHP extension pdo_$d is not loaded. Ask the host to enable it.");
    }
    $o = ['driver' => $d, 'root' => (string)($in['root'] ?? inst_default_root()), 'fallback' => !empty($in['fallback'])];
    if ($d === 'sqlite') {
        $o['path'] = (string)($in['path'] ?? '');
        $o['webroots'] = array_values(array_filter((array)($in['webroots'] ?? [])));
    } else {
        $o['host'] = trim((string)($in['host'] ?? 'localhost')) ?: 'localhost';
        if (!preg_match('/^[A-Za-z0-9._:-]{1,253}$/', $o['host'])) {
            fail('Host contains characters that are not allowed.');
        }
        $o['port'] = (int)($in['port'] ?? 0) ?: ($d === 'mysql' ? 3306 : 5432);
        if ($o['port'] < 1 || $o['port'] > 65535) {
            fail('Port must be 1-65535.');
        }
        $o['db'] = validName((string)($in['db'] ?? 'clinic'), 'Database name', 48);
        $o['setup_user'] = (string)($in['setup_user'] ?? '');
        if ($o['setup_user'] === '' || strlen($o['setup_user']) > 64) {
            fail('Enter the database account (1-64 characters).');
        }
        $o['setup_pass'] = (string)($in['setup_pass'] ?? '');
        $o['no_create'] = !empty($in['no_create']);
        $o['app_user'] = validName((string)($in['app_user'] ?? 'clinic_app') ?: 'clinic_app', 'App user');
        $o['app_host'] = (string)($in['app_host'] ?? '');
        if ($o['app_host'] !== '' && !preg_match('/^[A-Za-z0-9._%-]{1,60}$/', $o['app_host'])) {
            fail('App user host contains characters that are not allowed.');
        }
    }
    return $o;
}

function inst_sqlite_path(array $o): string
{
    $root = rtrim($o['root'], '/\\');
    $default = $root . '/storage/' . ($o['fallback'] ? 'clinic-' . bin2hex(random_bytes(8)) . '.sqlite' : 'clinic.sqlite');
    $path = trim($o['path']) !== '' ? $o['path'] : $default;
    if (!str_ends_with(strtolower($path), '.sqlite') && !str_ends_with(strtolower($path), '.db')) {
        fail('SQLite file name must end with .sqlite or .db.');
    }
    $why = insideDocroot($path, array_merge([$root . '/public'], $o['webroots']));
    if ($why !== null && !$o['fallback']) {
        fail("Refusing to put the SQLite file at $path: $why. "
            . 'Choose a folder above the web root, for example /home/you/clinic-data/clinic.sqlite. '
            . 'If your host allows nothing above the web root, tick the docroot-fallback option (CLI: --docroot-fallback).');
    }
    return $path;
}

/**
 * Connect (and when $create is true, create the database). Returns [PDO|null, cfg].
 */
function inst_prepare(array $o, bool $create): array
{
    $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
    $d = $o['driver'];
    if ($d === 'sqlite') {
        $path = inst_sqlite_path($o);
        $cfg = ['driver' => 'sqlite', 'path' => $path];
        if (!$create) {
            $anc = realpathLoose(dirname($path));
            while ($anc !== '' && !file_exists($anc) && dirname($anc) !== $anc) {
                $anc = dirname($anc);
            }
            if (!is_writable($anc)) {
                fail("Cannot write under $anc.");
            }
            if (is_file($path) && filesize($path) > 0) {
                $chk = new PDO('sqlite:' . $path, null, null, $opts);
                if ($chk->query("SELECT name FROM sqlite_master WHERE type='table' AND name='clinics'")->fetch()) {
                    fail("$path already holds a clinic database. Not touching it.");
                }
            }
            return [null, $cfg, 'SQLite ' . (new PDO('sqlite::memory:'))->query('select sqlite_version()')->fetchColumn() . ', file will be ' . realpathLoose($path)];
        }
        umask(0077);
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
            fail("Cannot create $dir");
        }
        @chmod($dir, 0700);
        if (is_file($path) && filesize($path) > 0) {
            $chk = new PDO('sqlite:' . $path, null, null, $opts);
            if ($chk->query("SELECT name FROM sqlite_master WHERE type='table' AND name='clinics'")->fetch()) {
                fail("$path already holds a clinic database. Not touching it.");
            }
        }
        $pdo = new PDO('sqlite:' . $path, null, null, $opts);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA journal_mode = WAL');
        @chmod($path, 0600);
        $cfg['path'] = realpath($path) ?: $path;
        return [$pdo, $cfg, ''];
    }
    $h = $o['host'];
    $p = $o['port'];
    $db = $o['db'];
    if ($d === 'mysql') {
        $base = "mysql:host=$h;port=$p;charset=utf8mb4";
        $pdo = new PDO($o['no_create'] ? "$base;dbname=$db" : $base, $o['setup_user'], $o['setup_pass'], $opts);
        $ver = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
        if ($create && !$o['no_create']) {
            $pdo->exec("CREATE DATABASE IF NOT EXISTS `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        }
        if (!$o['no_create']) {
            $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = ?');
            $st->execute([$db]);
            if ((int)$st->fetchColumn() === 0 && !$create) {
                return [null, ['driver' => 'mysql'], "MySQL $ver, database `$db` will be created"];
            }
            $pdo->exec("USE `$db`");
        }
        $pdo->exec("SET time_zone = '+00:00'");
        $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?');
        $st->execute([$db, 'clinics']);
        if ((int)$st->fetchColumn() > 0) {
            fail("Database `$db` already has the clinic tables. Not touching it.");
        }
        if ((float)$ver < 8.0 && stripos($ver, 'mariadb') === false) {
            fail("MySQL $ver is too old (8.0.16+ needed: older versions ignore CHECK constraints).");
        }
        return [$create ? $pdo : null, ['driver' => 'mysql', 'host' => $h, 'port' => $p, 'name' => $db, 'charset' => 'utf8mb4', 'timezone' => '+00:00'], "MySQL $ver"];
    }
    // pgsql
    if ($create && !$o['no_create']) {
        $adm = new PDO("pgsql:host=$h;port=$p;dbname=postgres", $o['setup_user'], $o['setup_pass'], $opts);
        $st = $adm->prepare('SELECT 1 FROM pg_database WHERE datname = ?');
        $st->execute([$db]);
        if (!$st->fetch()) {
            $adm->exec("CREATE DATABASE \"$db\" ENCODING 'UTF8' TEMPLATE template0");
        }
        $adm = null;
    }
    if (!$create && !$o['no_create']) {
        $adm = new PDO("pgsql:host=$h;port=$p;dbname=postgres", $o['setup_user'], $o['setup_pass'], $opts);
        $ver = (string)$adm->query('SHOW server_version')->fetchColumn();
        return [null, ['driver' => 'pgsql'], "PostgreSQL $ver, database \"$db\" will be created if missing"];
    }
    $pdo = new PDO("pgsql:host=$h;port=$p;dbname=$db", $o['setup_user'], $o['setup_pass'], $opts);
    $pdo->exec("SET TIME ZONE 'UTC'");
    $st = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = 'clinics'");
    if ((int)$st->fetchColumn() > 0) {
        fail("Database \"$db\" already has the clinic tables. Not touching it.");
    }
    return [$pdo, ['driver' => 'pgsql', 'host' => $h, 'port' => $p, 'name' => $db], 'PostgreSQL ' . $pdo->query('SHOW server_version')->fetchColumn()];
}

/** Schema + seed + least-privilege app user. Returns ['cfg' => array, 'report' => string[], 'app_user' => ?string]. */
function inst_schema(array $o): array
{
    $d = $o['driver'];
    [$pdo, $cfg] = inst_prepare($o, true);
    $schemaSql = ['sqlite' => SQL_SQLITE, 'mysql' => SQL_MYSQL, 'pgsql' => SQL_PGSQL][$d];
    $transactional = $d !== 'mysql';
    try {
        if ($transactional) {
            $pdo->beginTransaction();
        }
        foreach (sqlStatements($schemaSql) as $s) {
            $pdo->exec($s);
        }
        foreach (sqlStatements(SQL_SEED) as $s) {
            $pdo->exec($s);
        }
        $pdo->prepare('INSERT INTO schema_migrations (version, checksum) VALUES (?, ?)')->execute([SCHEMA_VERSION, hash('sha256', $schemaSql)]);
        if ($transactional) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($transactional && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fail('Schema install failed: ' . $e->getMessage() . ($d === 'mysql' ? ' MySQL cannot roll back DDL: drop the database and run again.' : ' Nothing was kept.'));
    }
    $appUser = null;
    if ($d !== 'sqlite') {
        if ($d === 'mysql') {
            $st = $pdo->prepare('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = ?');
            $st->execute([$cfg['name']]);
        } else {
            $st = $pdo->query("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE'");
        }
        $tables = [];
        foreach ($st->fetchAll() as $r) {
            $tables[] = (string)array_values($r)[0];
        }
        if ($o['no_create']) {
            $cfg += ['user' => $o['setup_user'], 'password' => $o['setup_pass']];
        } else {
            $appUser = $o['app_user'];
            $appPass = randomPassword();
            try {
                if ($d === 'mysql') {
                    $hosts = $o['app_host'] !== '' ? [$o['app_host']] : ['localhost', '127.0.0.1'];
                    foreach ($hosts as $h) {
                        $pdo->exec('CREATE USER ' . $pdo->quote($appUser) . '@' . $pdo->quote($h) . ' IDENTIFIED BY ' . $pdo->quote($appPass));
                        foreach ($tables as $t) {
                            $pdo->exec('GRANT ' . grantsFor($t) . " ON `{$cfg['name']}`.`$t` TO " . $pdo->quote($appUser) . '@' . $pdo->quote($h));
                        }
                    }
                } else {
                    $pdo->exec("CREATE ROLE \"$appUser\" LOGIN PASSWORD " . $pdo->quote($appPass));
                    $pdo->exec("REVOKE CONNECT ON DATABASE \"{$cfg['name']}\" FROM PUBLIC");
                    $pdo->exec("GRANT CONNECT ON DATABASE \"{$cfg['name']}\" TO \"$appUser\"");
                    $pdo->exec("GRANT USAGE ON SCHEMA public TO \"$appUser\"");
                    foreach ($tables as $t) {
                        $pdo->exec('GRANT ' . grantsFor($t) . " ON \"$t\" TO \"$appUser\"");
                    }
                    // Identity columns read their sequence on INSERT, and a table grant does not cover it.
                    $pdo->exec("GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO \"$appUser\"");
                }
            } catch (Throwable $e) {
                fail('The schema was installed but creating the app user failed: ' . $e->getMessage()
                    . " A user named '$appUser' probably exists already. Use another app user name on a fresh database.");
            }
            $cfg += ['user' => $appUser, 'password' => $appPass];
        }
    }
    $report = [];
    if ($d === 'sqlite') {
        $report[] = 'tables: ' . $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchColumn();
        $report[] = 'foreign_key_check violations: ' . count($pdo->query('PRAGMA foreign_key_check')->fetchAll());
        $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
    } elseif ($d === 'mysql') {
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ?');
        $st->execute([$cfg['name']]);
        $report[] = 'tables: ' . $st->fetchColumn();
    } else {
        $report[] = 'tables: ' . $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = current_schema() AND table_type='BASE TABLE'")->fetchColumn();
    }
    foreach (['species', 'breeds', 'roles', 'permissions', 'role_permissions'] as $t) {
        $report[] = "$t: " . $pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn();
    }
    return ['cfg' => $cfg, 'report' => $report, 'app_user' => $appUser];
}

function inst_cfg_connect(array $cfg): PDO
{
    $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
    if ($cfg['driver'] === 'sqlite') {
        $pdo = new PDO('sqlite:' . $cfg['path'], null, null, $opts);
        $pdo->exec('PRAGMA foreign_keys = ON');
        return $pdo;
    }
    if ($cfg['driver'] === 'mysql') {
        $pdo = new PDO("mysql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['name']};charset=utf8mb4", $cfg['user'], $cfg['password'], $opts);
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }
    $pdo = new PDO("pgsql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['name']}", $cfg['user'], $cfg['password'], $opts);
    $pdo->exec("SET TIME ZONE 'UTC'");
    return $pdo;
}

function inst_validate_admin(string $clinic, string $user, string $name, string $pass, ?string $pass2 = null): array
{
    $user = strtolower(trim($user));
    if (!preg_match('//u', $clinic . $name)) {
        fail('Text must be valid UTF-8.');
    }
    if (trim($clinic) === '' || ulen($clinic) > 150) {
        fail('Clinic name is required (up to 150 characters).');
    }
    if (!preg_match('/^[a-z0-9._-]{3,64}$/', $user)) {
        fail('Username: 3-64 characters, lowercase letters, digits, dot, dash, underscore.');
    }
    if (trim($name) === '' || ulen($name) > 100) {
        fail('Display name is required (up to 100 characters).');
    }
    if ($pass2 !== null && $pass !== $pass2) {
        fail('The two passwords differ.');
    }
    if (strlen($pass) < 12) {
        fail('Password must be at least 12 characters.');
    }
    if (strtolower($pass) === $user) {
        fail('Password must not equal the username.');
    }
    return [trim($clinic), $user, trim($name)];
}

/** Admin user, config file, web rules, lock. Uses the app credentials, not the setup account. */
function inst_admin(array $cfg, string $root, bool $fallback, string $clinic, string $user, string $name, string $pass): array
{
    [$clinic, $user, $name] = inst_validate_admin($clinic, $user, $name, $pass);
    $pdo = inst_cfg_connect($cfg);
    $tx = $cfg['driver'] !== 'mysql';
    try {
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE clinics SET name = ? WHERE slug = 'main'")->execute([$clinic]);
        $hash = password_hash($pass, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT);
        $pdo->prepare("INSERT INTO users (clinic_id, username, display_name, password_hash) SELECT id, ?, ?, ? FROM clinics WHERE slug = 'main'")->execute([$user, $name, $hash]);
        $pdo->prepare("INSERT INTO user_roles (clinic_id, user_id, role_id) SELECT u.clinic_id, u.id, r.id FROM users u JOIN roles r ON r.clinic_id = u.clinic_id AND r.code = 'admin' WHERE u.username = ?")->execute([$user]);
        $pdo->prepare("INSERT INTO audit_log (clinic_id, user_id, action, entity, details) SELECT u.clinic_id, u.id, 'install', 'system', ? FROM users u WHERE u.username = ?")
            ->execute([json_encode(['schema' => SCHEMA_VERSION, 'engine' => $cfg['driver']]), $user]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fail('Creating the admin failed: ' . $e->getMessage());
    }
    $users = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    umask(0077);
    $cfgPath = $root . '/config/database.php';
    if (!is_dir($root . '/config') && !mkdir($root . '/config', 0700, true)) {
        fail("Cannot create $root/config");
    }
    if (file_put_contents($cfgPath, "<?php\n// Generated by install.php. Secret. Keep outside the web root, never commit.\nreturn " . var_export($cfg, true) . ";\n") === false) {
        fail("Cannot write $cfgPath");
    }
    @chmod($cfgPath, 0600);
    $deploy = deployFiles($root, $fallback);
    file_put_contents(inst_lock_path($root), 'installed ' . gmdate('c') . "\n");
    @chmod(inst_lock_path($root), 0600);
    @unlink($root . '/storage/install.key');
    return ['cfgPath' => $cfgPath, 'deploy' => $deploy, 'users' => $users];
}

// ---------------------------------------------------------------- CLI

function inst_cli(): void
{
    $o = getopt('', ['driver:', 'root:', 'webroot:', 'path:', 'host:', 'port:', 'db:', 'db-user:', 'db-pass-env:',
        'app-user:', 'app-host:', 'no-create', 'docroot-fallback', 'admin-user:', 'admin-name:', 'admin-pass-env:',
        'clinic-name:', 'deploy-only', 'help']);
    if (isset($o['help'])) {
        out("Web wizard: open install.php in a browser.\nCLI options:\n  --driver=mysql|sqlite|pgsql   (default mysql)\n  --root=DIR                    project root (default: parent of public/, or this folder)\n"
            . "  --webroot=DIR                 extra web root the SQLite file must stay out of\n"
            . "  --path=FILE                   SQLite file (default ROOT/storage/clinic.sqlite)\n"
            . "  --host= --port= --db=         server and database name (default localhost, 3306/5432, clinic)\n"
            . "  --db-user= --db-pass-env=VAR  privileged setup account (creates the database and the app user)\n"
            . "  --app-user= --app-host=       dedicated application user (default clinic_app)\n"
            . "  --no-create                   shared hosting: database and user already exist; --db-user is used by the app\n"
            . "  --docroot-fallback            allow the SQLite file inside a web root (only if the host forbids anything else)\n"
            . "  --clinic-name= --admin-user= --admin-name= --admin-pass-env=VAR\n  --deploy-only                 only write .htaccess and nginx example files");
        return;
    }
    $root = rtrim(str_replace('\\', '/', realpath((string)($o['root'] ?? inst_default_root())) ?: inst_default_root()), '/');
    $fallback = isset($o['docroot-fallback']);
    if (isset($o['deploy-only'])) {
        out('Writing web-server rules under ' . $root);
        foreach (deployFiles($root, $fallback) as $l) {
            out('  ' . $l);
        }
        return;
    }
    if (inst_locked($root)) {
        fail('Already installed (config/installed.lock or config/database.php exists). Delete the lock only if you really mean to reinstall.');
    }
    $driver = strtolower((string)($o['driver'] ?? ask('Database engine (mysql, sqlite, pgsql)', 'mysql')));
    out("\n== Clinic and first admin ==");
    $clinicName = (string)($o['clinic-name'] ?? ask('Clinic name', 'My Clinic'));
    $adminUser = (string)($o['admin-user'] ?? ask('Admin username', 'admin'));
    $adminName = (string)($o['admin-name'] ?? ask('Admin display name', 'Administrator'));
    if (isset($o['admin-pass-env'])) {
        $adminPass = (string)getenv((string)$o['admin-pass-env']);
        $pass2 = null;
    } else {
        if (DIRECTORY_SEPARATOR !== '/') {
            out('Note: on Windows the password is visible while you type.');
        }
        $adminPass = ask('Admin password (at least 12 characters)', null, true);
        $pass2 = ask('Repeat password', null, true);
    }
    [$clinicName, $adminUser, $adminName] = inst_validate_admin($clinicName, $adminUser, $adminName, $adminPass, $pass2);
    $in = ['driver' => $driver, 'root' => $root, 'fallback' => $fallback, 'webroots' => isset($o['webroot']) ? [(string)$o['webroot']] : []];
    out("\n== Database ($driver) ==");
    if ($driver === 'sqlite') {
        $in['path'] = (string)($o['path'] ?? '');
    } else {
        $nc = isset($o['no-create']);
        $in['host'] = (string)($o['host'] ?? ask(($driver === 'mysql' ? 'MySQL' : 'PostgreSQL') . ' host', 'localhost'));
        $in['port'] = (int)($o['port'] ?? ask('Port', $driver === 'mysql' ? '3306' : '5432'));
        $in['db'] = (string)($o['db'] ?? ask('Database name', 'clinic'));
        $in['setup_user'] = (string)($o['db-user'] ?? ask($nc ? 'Database user (already created)' : 'Privileged account used for setup only', $nc ? null : ($driver === 'mysql' ? 'root' : 'postgres')));
        $in['setup_pass'] = isset($o['db-pass-env']) ? (string)getenv((string)$o['db-pass-env']) : ask('Password for that account (hidden)', '', true);
        $in['no_create'] = $nc;
        $in['app_user'] = (string)($o['app-user'] ?? 'clinic_app');
        $in['app_host'] = (string)($o['app-host'] ?? '');
    }
    $in = inst_normalise($in);
    if ($driver === 'sqlite') {
        $why = insideDocroot(inst_sqlite_path($in), [$root . '/public']);
        if ($why !== null) {
            out("WARNING: $why. Fallback mode: random file name and deny rules; prefer MySQL on this host.");
        }
    }
    $res = inst_schema($in);
    $cfg = $res['cfg'];
    $adm = inst_admin($cfg, $root, $fallback, $clinicName, $adminUser, $adminName, $adminPass);
    unset($adminPass, $pass2, $in);
    out("\n== Done ==");
    foreach ($res['report'] as $l) {
        out('  ' . $l);
    }
    out('  users: ' . $adm['users']);
    out('Engine:        ' . $driver);
    if ($driver === 'sqlite') {
        $real = $cfg['path'];
        out("SQLite file:   $real");
        out('File mode:     ' . substr(sprintf('%o', fileperms($real)), -4) . ' (owner read/write only); folder mode ' . substr(sprintf('%o', fileperms(dirname($real))), -4));
        if (DIRECTORY_SEPARATOR !== '/') {
            out('Windows: chmod has no effect here. Restrict the folder with: icacls "' . dirname($real) . '" /inheritance:r /grant:r "%USERNAME%":F');
        }
        out('SQLite has no users or grants. Whoever can read this file can read everything. Back it up encrypted.');
    } elseif ($res['app_user'] !== null) {
        out("App user:      {$res['app_user']} (privileges on this database only; password saved in {$adm['cfgPath']})");
    }
    out("Admin login:   $adminUser (role admin)");
    out("Config file:   {$adm['cfgPath']} (mode 0600)");
    out('Installer lock: ' . inst_lock_path($root));
    out('Web rules:');
    foreach ($adm['deploy'] as $l) {
        out('  ' . $l);
    }
    out('Next: delete install.php, and put only public/ under the web server document root.');
}

// ---------------------------------------------------------------- web wizard

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function inst_page(string $title, string $body, int $code = 200, int $step = -1): void
{
    if (!headers_sent()) {
        http_response_code($code);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    }
    $names = ['إثبات الملكية', 'فحص المتطلبات', 'قاعدة البيانات', 'إنشاء الجداول', 'حساب المدير', 'انتهى'];
    $nav = '';
    if ($step >= 0) {
        foreach ($names as $i => $n) {
            $cls = $i === $step ? 'on' : ($i < $step ? 'done' : '');
            $nav .= '<li class="' . $cls . '">' . h($n) . '</li>';
        }
        $nav = '<ol class="steps">' . $nav . '</ol>';
    }
    echo '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow"><title>' . h($title) . '</title><style>'
        . 'body{font-family:system-ui,"Segoe UI",Tahoma,sans-serif;background:#f4f4f1;color:#1b1b1b;margin:0}'
        . 'main{max-width:760px;margin:24px auto;background:#fff;border:1px solid #ccc;border-radius:8px;padding:20px 26px}'
        . 'h1{font-size:20px;margin:0 0 6px}h2{font-size:17px}code,.l{direction:ltr;unicode-bidi:embed;font-family:ui-monospace,Consolas,monospace;font-size:13px}'
        . '.steps{display:flex;gap:6px;list-style:none;padding:0;margin:12px 0 18px;flex-wrap:wrap}.steps li{padding:4px 10px;border-radius:12px;background:#eee;font-size:12px}'
        . '.steps .on{background:#222;color:#fff}.steps .done{background:#cfe8cf}'
        . 'table{border-collapse:collapse;width:100%}td,th{border:1px solid #ccc;padding:5px 8px;text-align:right;font-size:14px}'
        . '.ok{color:#116611;font-weight:700}.warn{color:#8a5a00;font-weight:700}.fail{color:#a00000;font-weight:700}'
        . 'label{display:block;margin:10px 0 3px;font-weight:600}input[type=text],input[type=password],input[type=number]{width:100%;box-sizing:border-box;padding:7px;border:1px solid #999;border-radius:4px;direction:ltr;text-align:left}'
        . '.err{background:#fde8e8;border:1px solid #c33;padding:8px 12px;border-radius:5px;margin:10px 0;direction:ltr;text-align:left;white-space:pre-wrap}'
        . '.info{background:#e8f3e8;border:1px solid #6a6;padding:8px 12px;border-radius:5px;margin:10px 0}.note{background:#fafaf0;border:1px solid #bb9;padding:8px 12px;border-radius:5px;margin:10px 0;font-size:14px}'
        . 'button{background:#222;color:#fff;border:0;border-radius:5px;padding:9px 18px;font-size:15px;cursor:pointer;margin-top:14px}'
        . '.eng{display:flex;gap:16px;margin:8px 0}.eng label{font-weight:400;margin:0}fieldset{border:1px solid #bbb;border-radius:6px;margin:12px 0}</style></head><body><main><h1>تثبيت نظام العيادة</h1>'
        . $nav . $body . '</main></body></html>';
}

function inst_form(string $action, string $inner, string $btn): string
{
    return '<form method="post" action="" autocomplete="off"><input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">'
        . '<input type="hidden" name="action" value="' . h($action) . '">' . $inner . '<button type="submit">' . h($btn) . '</button></form>';
}

function inst_web(): void
{
    $root = rtrim(inst_default_root(), '/');
    if (inst_locked($root)) {
        inst_page('مقفول', '<h2>التثبيت تم وتم قفل الـ installer</h2><p>لا يمكن تشغيله مرة ثانية. امسح الملف <span class="l">install.php</span> من السيرفر.</p>', 403);
        return;
    }
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $cookiePath = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/') . '/';
    session_name('clinic_install');
    @session_set_cookie_params(['path' => $cookiePath, 'httponly' => true, 'samesite' => 'Strict', 'secure' => $https]);
    @ini_set('session.use_strict_mode', '1');
    @session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    $step = (int)($_SESSION['step'] ?? 0);
    if ($step > 0 && empty($_SESSION['auth'])) {
        $step = 0;
    }
    $err = null;
    $info = null;
    $keyFile = $root . '/storage/install.key';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!hash_equals((string)$_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
            inst_page('طلب مرفوض', '<p class="err">Invalid or expired form. Reload the page.</p>', 400);
            return;
        }
        $act = (string)($_POST['action'] ?? '');
        try {
            if ($act === 'key' && $step === 0) {
                $given = trim((string)($_POST['key'] ?? ''));
                if (is_file($keyFile) && hash_equals(trim((string)file_get_contents($keyFile)), $given) && $given !== '') {
                    @session_regenerate_id(true);
                    $_SESSION['auth'] = true;
                    $_SESSION['step'] = $step = 1;
                } else {
                    usleep(600000);
                    fail('The key does not match.');
                }
            } elseif ($act === 'checks' && $step === 1) {
                if (!inst_checks_ok(inst_checks($root))) {
                    fail('Fix the red items first.');
                }
                $_SESSION['step'] = $step = 2;
            } elseif ($act === 'conn' && $step === 2) {
                $in = [
                    'driver' => (string)($_POST['driver'] ?? 'mysql'), 'root' => $root, 'fallback' => !empty($_POST['fallback']),
                    'webroots' => [str_replace('\\', '/', __DIR__)], 'path' => (string)($_POST['path'] ?? ''),
                    'host' => (string)($_POST['host'] ?? ''), 'port' => (string)($_POST['port'] ?? ''), 'db' => (string)($_POST['db'] ?? ''),
                    'setup_user' => (string)($_POST['setup_user'] ?? ''), 'setup_pass' => (string)($_POST['setup_pass'] ?? ''),
                    'no_create' => !empty($_POST['no_create']), 'app_user' => (string)($_POST['app_user'] ?? ''), 'app_host' => (string)($_POST['app_host'] ?? ''),
                ];
                $_SESSION['form'] = $in;
                $n = inst_normalise($in);
                $res = inst_prepare($n, false);
                $_SESSION['in'] = $n;
                $_SESSION['probe'] = $res[2];
                $_SESSION['step'] = $step = 3;
            } elseif ($act === 'create' && $step === 3) {
                $res = inst_schema($_SESSION['in']);
                $_SESSION['cfg'] = $res['cfg'];
                $_SESSION['report'] = $res['report'];
                $_SESSION['app_user'] = $res['app_user'];
                $_SESSION['in']['setup_pass'] = '';
                $_SESSION['step'] = $step = 4;
            } elseif ($act === 'admin' && $step === 4) {
                [$cn, $un, $dn] = inst_validate_admin((string)($_POST['clinic'] ?? ''), (string)($_POST['user'] ?? ''), (string)($_POST['name'] ?? ''), (string)($_POST['pass'] ?? ''), (string)($_POST['pass2'] ?? ''));
                $adm = inst_admin($_SESSION['cfg'], $root, !empty($_SESSION['in']['fallback']), $cn, $un, $dn, (string)($_POST['pass'] ?? ''));
                $final = ['adm' => $adm, 'user' => $un, 'driver' => $_SESSION['cfg']['driver'], 'path' => $_SESSION['cfg']['path'] ?? null,
                    'app_user' => $_SESSION['app_user'], 'report' => $_SESSION['report']];
                $_SESSION = [];
                @session_destroy();
                $renamed = @rename(__FILE__, __FILE__ . '.locked');
                inst_finish_page($final, $renamed, $root);
                return;
            } else {
                fail('Unexpected request for this step.');
            }
        } catch (Throwable $e) {
            $err = $e->getMessage();
        }
    }
    inst_render($step, $root, $keyFile, $err, $info);
}

function inst_finish_page(array $f, bool $renamed, string $root): void
{
    $b = '<h2>تم التثبيت</h2><div class="info">قاعدة البيانات جاهزة والمدير <span class="l">' . h($f['user']) . '</span> اتعمل.</div><table>';
    foreach ($f['report'] as $r) {
        $b .= '<tr><td class="l">' . h($r) . '</td></tr>';
    }
    $b .= '</table><ul><li>الـ engine: <span class="l">' . h($f['driver']) . '</span></li>';
    if ($f['driver'] === 'sqlite' && $f['path']) {
        $b .= '<li>ملف SQLite: <span class="l">' . h((string)$f['path']) . '</span> (0600، المجلد 0700). SQLite لا فيه مستخدمين ولا صلاحيات، وأي backup لازم يتشفّر.</li>';
    }
    if ($f['app_user']) {
        $b .= '<li>مستخدم التطبيق: <span class="l">' . h($f['app_user']) . '</span> (صلاحيات على هذه الداتابيز فقط، وباسورده في config/database.php)</li>';
    }
    $b .= '<li>ملف الإعداد: <span class="l">' . h($f['adm']['cfgPath']) . '</span> (0600)</li></ul><div class="note">';
    $b .= $renamed ? 'الـ installer اتقفل واتغيّر اسمه إلى <span class="l">install.php.locked</span>. امسحه من السيرفر.'
        : 'الـ installer اتقفل (ملف <span class="l">config/installed.lock</span>) لكن مقدرتش أغيّر اسمه. <b>امسح install.php من السيرفر الآن.</b>';
    $b .= '</div><p>قواعد الويب اتكتبت:</p><ul>';
    foreach ($f['adm']['deploy'] as $l) {
        $b .= '<li class="l">' . h($l) . '</li>';
    }
    $b .= '</ul>';
    inst_page('تم', $b, 200, 5);
}

function inst_render(int $step, string $root, string $keyFile, ?string $err, ?string $info): void
{
    $e = $err !== null ? '<div class="err">' . h($err) . '</div>' : '';
    $in = (array)($_SESSION['form'] ?? []);
    $v = fn(string $k, string $d = '') => h((string)($in[$k] ?? $d));
    if ($step === 0) {
        if (!is_file($keyFile)) {
            umask(0077);
            if (!is_dir(dirname($keyFile))) {
                @mkdir(dirname($keyFile), 0700, true);
            }
            @file_put_contents($keyFile, bin2hex(random_bytes(16)));
            @chmod($keyFile, 0600);
        }
        $ok = is_file($keyFile);
        $b = '<h2>أولاً: إثبات إنك صاحب السيرفر</h2><p>أي شخص يفتح هذه الصفحة قبل التثبيت يقدر يسيطر على النظام، فالـ installer يطلب مفتاحاً موجوداً على السيرفر نفسه.</p>'
            . ($ok ? '<p>افتح الملف التالي عن طريق FTP أو File Manager وانسخ محتواه هنا:</p><p class="l">' . h($keyFile) . '</p>'
                . inst_form('key', '<label>المفتاح</label><input type="text" name="key" autocomplete="off">', 'متابعة')
                : '<div class="err">Cannot create ' . h($keyFile) . '. Make the folder writable by PHP, then reload.</div>');
        inst_page('تثبيت', $e . $b, 200, 0);
        return;
    }
    if ($step === 1) {
        $checks = inst_checks($root);
        $rows = '';
        foreach ($checks as [$n, $l, $d]) {
            $rows .= '<tr><td class="l">' . h($n) . '</td><td class="' . h($l) . '">' . h(strtoupper($l)) . '</td><td class="l">' . h($d) . '</td></tr>';
        }
        $b = '<h2>فحص المتطلبات</h2><table><tr><th>البند</th><th>الحالة</th><th>التفاصيل</th></tr>' . $rows . '</table>'
            . (inst_checks_ok($checks) ? inst_form('checks', '', 'متابعة') : '<div class="err">There are red items. Fix them and reload this page.</div>');
        inst_page('المتطلبات', $e . $b, 200, 1);
        return;
    }
    if ($step === 2) {
        $drv = (string)($in['driver'] ?? 'mysql');
        $radio = '';
        foreach (['mysql' => 'MySQL / MariaDB (الافتراضي)', 'sqlite' => 'SQLite (بدون سيرفر)', 'pgsql' => 'PostgreSQL'] as $k => $lbl) {
            $dis = extension_loaded('pdo_' . $k) ? '' : ' disabled';
            $radio .= '<label><input type="radio" name="driver" value="' . $k . '"' . ($drv === $k ? ' checked' : '') . $dis . '> ' . h($lbl . ($dis ? ' (extension غير موجودة)' : '')) . '</label>';
        }
        $inner = '<div class="eng">' . $radio . '</div>'
            . '<fieldset><legend>MySQL / PostgreSQL</legend>'
            . '<label>Host</label><input type="text" name="host" value="' . $v('host', 'localhost') . '">'
            . '<label>Port (فاضي = الافتراضي)</label><input type="text" name="port" value="' . $v('port') . '">'
            . '<label>Database name</label><input type="text" name="db" value="' . $v('db', 'clinic') . '">'
            . '<label>الحساب (يُستخدم للتثبيت فقط، ويُنشأ مستخدم تطبيق مخصص)</label><input type="text" name="setup_user" value="' . $v('setup_user', 'root') . '">'
            . '<label>الباسورد</label><input type="password" name="setup_pass" autocomplete="new-password">'
            . '<label>اسم مستخدم التطبيق الجديد</label><input type="text" name="app_user" value="' . $v('app_user', 'clinic_app') . '">'
            . '<label><input type="checkbox" name="no_create" value="1"' . (!empty($in['no_create']) ? ' checked' : '') . '> الداتابيز والمستخدم موجودين مسبقاً (استضافة مشتركة): لا تنشئ شيئاً واستخدم هذا الحساب في التطبيق</label></fieldset>'
            . '<fieldset><legend>SQLite</legend><label>مسار الملف (فاضي = ' . h($root) . '/storage/clinic.sqlite). لازم يكون خارج الـ web root</label>'
            . '<input type="text" name="path" value="' . $v('path') . '">'
            . '<label><input type="checkbox" name="fallback" value="1"' . (!empty($in['fallback']) ? ' checked' : '') . '> الاستضافة لا تسمح بأي شيء فوق public_html: اسمح بالملف داخل الـ web root باسم عشوائي مع قواعد deny (آخر حل)</label></fieldset>';
        inst_page('قاعدة البيانات', $e . '<h2>اختيار قاعدة البيانات واختبار الاتصال</h2>' . inst_form('conn', $inner, 'اختبر الاتصال ومتابعة'), 200, 2);
        return;
    }
    if ($step === 3) {
        $b = '<h2>إنشاء الجداول والبيانات المرجعية</h2><div class="info">الاتصال شغال: <span class="l">' . h((string)($_SESSION['probe'] ?? '')) . '</span></div>'
            . '<p>سيتم إنشاء 32 جدول، والبيانات المرجعية (سلالات، أدوار، صلاحيات...)، ومستخدم تطبيق بأقل صلاحيات لو اخترت ذلك.</p>'
            . inst_form('create', '', 'إنشاء');
        inst_page('إنشاء', $e . $b, 200, 3);
        return;
    }
    if ($step === 4) {
        $rep = '';
        foreach ((array)($_SESSION['report'] ?? []) as $r) {
            $rep .= '<li class="l">' . h($r) . '</li>';
        }
        $inner = '<label>اسم العيادة</label><input type="text" name="clinic" value="My Clinic">'
            . '<label>Username (حروف صغيرة وأرقام)</label><input type="text" name="user" value="admin">'
            . '<label>الاسم الظاهر</label><input type="text" name="name" value="Administrator">'
            . '<label>الباسورد (12 حرف على الأقل)</label><input type="password" name="pass" autocomplete="new-password">'
            . '<label>تأكيد الباسورد</label><input type="password" name="pass2" autocomplete="new-password">';
        $b = '<h2>حساب المدير</h2><div class="info">الجداول اتعملت:<ul>' . $rep . '</ul></div>' . inst_form('admin', $inner, 'إنهاء التثبيت وقفل الـ installer');
        inst_page('المدير', $e . $b, 200, 4);
        return;
    }
    inst_page('تثبيت', '<p>Reload.</p>', 200, 0);
}

// ---------------------------------------------------------------- entry

if (!defined('INSTALL_AS_LIBRARY')) {
    if (PHP_SAPI === 'cli') {
        try {
            inst_cli();
        } catch (Throwable $e) {
            fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
            exit(1);
        }
    } else {
        inst_web();
    }
}
