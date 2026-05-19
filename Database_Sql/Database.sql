/* municipal_assets - Safe re-runnable schema for XAMPP (MariaDB/phpMyAdmin) */

CREATE DATABASE IF NOT EXISTS municipal_assets
  DEFAULT CHARACTER SET utf8mb4
  DEFAULT COLLATE utf8mb4_unicode_ci;

USE municipal_assets;

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- Drop in safe dependency order (prevents “already exists” and FK errors)
DROP TABLE IF EXISTS project_payments;
DROP TABLE IF EXISTS in_progress_projects;
DROP TABLE IF EXISTS ownership_documents;

DROP TABLE IF EXISTS productive_properties;
DROP TABLE IF EXISTS property_attachments;
DROP TABLE IF EXISTS non_productive_properties;

DROP TABLE IF EXISTS properties;
DROP TABLE IF EXISTS addresses;

DROP TABLE IF EXISTS streets;
DROP TABLE IF EXISTS neighborhoods;
DROP TABLE IF EXISTS districts;

DROP TABLE IF EXISTS property_usages;
DROP TABLE IF EXISTS property_designations;

DROP TABLE IF EXISTS users;

SET FOREIGN_KEY_CHECKS = 1;

-- =========================
-- LOOKUPS
-- =========================
CREATE TABLE IF NOT EXISTS districts (
  district_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name_ar VARCHAR(120) NOT NULL,
  name_fr VARCHAR(120) NULL,
  PRIMARY KEY (district_id),
  UNIQUE KEY uq_district_name_ar (name_ar)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS neighborhoods (
  neighborhood_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  district_id INT UNSIGNED NOT NULL,
  name_ar VARCHAR(120) NOT NULL,
  name_fr VARCHAR(120) NULL,
  PRIMARY KEY (neighborhood_id),
  UNIQUE KEY uq_neighborhood (district_id, name_ar),
  KEY idx_neighborhood_district (district_id),
  CONSTRAINT fk_neighborhood_district
    FOREIGN KEY (district_id) REFERENCES districts(district_id)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS streets (
  street_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  neighborhood_id INT UNSIGNED NOT NULL,
  name_ar VARCHAR(160) NOT NULL,
  name_fr VARCHAR(160) NULL,
  PRIMARY KEY (street_id),
  UNIQUE KEY uq_street (neighborhood_id, name_ar),
  KEY idx_street_neighborhood (neighborhood_id),
  CONSTRAINT fk_street_neighborhood
    FOREIGN KEY (neighborhood_id) REFERENCES neighborhoods(neighborhood_id)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS property_designations (
  designation_id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name_ar VARCHAR(80) NOT NULL,
  name_fr VARCHAR(80) NULL,
  is_revenue_generating TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (designation_id),
  UNIQUE KEY uq_designation_name_ar (name_ar),
  KEY idx_designation_revenue (is_revenue_generating)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS property_usages (
  usage_id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name_ar VARCHAR(60) NOT NULL,
  name_fr VARCHAR(60) NULL,
  PRIMARY KEY (usage_id),
  UNIQUE KEY uq_usage_name_ar (name_ar)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================
-- ADDRESS
-- =========================
CREATE TABLE IF NOT EXISTS addresses (
  address_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  district_id INT UNSIGNED NULL,
  neighborhood_id INT UNSIGNED NULL,
  street_id INT UNSIGNED NULL,
  location_note VARCHAR(255) NULL,
  address_text VARCHAR(500) NOT NULL,
  PRIMARY KEY (address_id),
  KEY idx_address_district (district_id),
  KEY idx_address_neighborhood (neighborhood_id),
  KEY idx_address_street (street_id),
  CONSTRAINT fk_address_district
    FOREIGN KEY (district_id) REFERENCES districts(district_id)
    ON UPDATE CASCADE ON DELETE SET NULL,
  CONSTRAINT fk_address_neighborhood
    FOREIGN KEY (neighborhood_id) REFERENCES neighborhoods(neighborhood_id)
    ON UPDATE CASCADE ON DELETE SET NULL,
  CONSTRAINT fk_address_street
    FOREIGN KEY (street_id) REFERENCES streets(street_id)
    ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================
-- PROPERTIES (SUPERTYPE)
-- =========================
CREATE TABLE IF NOT EXISTS properties (
  property_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

  module ENUM('NON_PRODUCTIVE','PRODUCTIVE','IN_PROGRESS') NOT NULL,
  module_serial INT UNSIGNED NOT NULL,

  inventory_number VARCHAR(255) NULL,
  inventory_number_bidx CHAR(64) NULL,
  designation_id SMALLINT UNSIGNED NULL,
  designation_text VARCHAR(80) NULL,

  address_id BIGINT UNSIGNED NULL,

  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  PRIMARY KEY (property_id),

  UNIQUE KEY uq_property_module_serial (module, module_serial),
  UNIQUE KEY uq_property_inventory_bidx (inventory_number_bidx),
  KEY idx_property_module (module),
  KEY idx_property_designation (designation_id),
  KEY idx_property_address (address_id),

  CONSTRAINT fk_property_designation
    FOREIGN KEY (designation_id) REFERENCES property_designations(designation_id)
    ON UPDATE CASCADE ON DELETE SET NULL,
  CONSTRAINT fk_property_address
    FOREIGN KEY (address_id) REFERENCES addresses(address_id)
    ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================
-- NON-PRODUCTIVE (1:1)
-- =========================
CREATE TABLE IF NOT EXISTS non_productive_properties (
  property_id BIGINT UNSIGNED NOT NULL,

  boundaries TEXT NULL,
  coordinates_text VARCHAR(120) NULL,
  coordinates POINT NULL,
  area_m2 DECIMAL(12,2) NOT NULL,
  components TEXT NULL,
  construction_year SMALLINT UNSIGNED NULL,

  PRIMARY KEY (property_id),
  KEY idx_np_year (construction_year),

  CONSTRAINT fk_np_property
    FOREIGN KEY (property_id) REFERENCES properties(property_id)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS property_attachments (
  attachment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  property_id BIGINT UNSIGNED NOT NULL,
  kind ENUM('BLOCK_PLAN','PHOTO','DOCUMENT','OTHER') NOT NULL DEFAULT 'OTHER',
  file_name VARCHAR(255) NOT NULL,
  mime_type VARCHAR(120) NULL,
  file_url VARCHAR(800) NOT NULL,
  uploaded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (attachment_id),
  KEY idx_attachment_property (property_id, kind),
  CONSTRAINT fk_attachment_property
    FOREIGN KEY (property_id) REFERENCES properties(property_id)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================
-- PRODUCTIVE (1:1)
-- =========================
CREATE TABLE IF NOT EXISTS productive_properties (
  property_id BIGINT UNSIGNED NOT NULL,

  unit_number VARCHAR(40) NULL,
  construction_date DATE NULL,
  usage_id SMALLINT UNSIGNED NULL,
  usage_text VARCHAR(60) NULL,

  PRIMARY KEY (property_id),
  KEY idx_prod_unit (unit_number),
  KEY idx_prod_build_date (construction_date),
  KEY idx_prod_usage (usage_id),

  CONSTRAINT fk_prod_property
    FOREIGN KEY (property_id) REFERENCES properties(property_id)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT fk_prod_usage
    FOREIGN KEY (usage_id) REFERENCES property_usages(usage_id)
    ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================
-- IN-PROGRESS (1:1) + DOCUMENTS + PAYMENTS (1:N)
-- =========================
CREATE TABLE IF NOT EXISTS ownership_documents (
  ownership_document_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  deed_type VARCHAR(120) NOT NULL,
  deed_number VARCHAR(80) NULL,
  deed_date DATE NULL,
  notes TEXT NULL,
  PRIMARY KEY (ownership_document_id),
  KEY idx_deed_type (deed_type),
  KEY idx_deed_date (deed_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS in_progress_projects (
  property_id BIGINT UNSIGNED NOT NULL,

  status_text VARCHAR(120) NULL,
  ownership_document_id BIGINT UNSIGNED NULL,

  contract_amount DECIMAL(16,2) NOT NULL DEFAULT 0.00,
  contract_end_date DATE NULL,

  PRIMARY KEY (property_id),
  KEY idx_ip_end_date (contract_end_date),
  KEY idx_ip_deed (ownership_document_id),

  CONSTRAINT fk_ip_property
    FOREIGN KEY (property_id) REFERENCES properties(property_id)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT fk_ip_ownership_document
    FOREIGN KEY (ownership_document_id) REFERENCES ownership_documents(ownership_document_id)
    ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_payments (
  project_payment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  property_id BIGINT UNSIGNED NOT NULL,
  fiscal_year SMALLINT UNSIGNED NOT NULL,
  amount DECIMAL(16,2) NOT NULL,
  payment_date DATE NULL,
  note VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

  PRIMARY KEY (project_payment_id),
  UNIQUE KEY uq_project_payment_year (property_id, fiscal_year),
  KEY idx_project_payment_property (property_id),
  KEY idx_project_payment_year (fiscal_year),

  CONSTRAINT fk_project_payment_project
    FOREIGN KEY (property_id) REFERENCES in_progress_projects(property_id)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================
-- OPTIONAL USERS
-- =========================
CREATE TABLE IF NOT EXISTS users (
  user_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  username VARCHAR(60) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  full_name VARCHAR(160) NULL,
  role ENUM('ADMIN','CLERK','VIEWER') NOT NULL DEFAULT 'CLERK',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  UNIQUE KEY uq_user_username (username),
  KEY idx_user_role (role),
  KEY idx_user_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;