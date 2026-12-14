CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(160) NOT NULL,
  email VARCHAR(190) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('admin','member') NOT NULL DEFAULT 'member',
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS projects (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(80) NOT NULL,
  name VARCHAR(255) NOT NULL,
  project_type VARCHAR(120) NOT NULL DEFAULT '',
  owner_company VARCHAR(190) NOT NULL DEFAULT '',
  description TEXT NULL,
  status VARCHAR(80) NOT NULL DEFAULT 'Đang thực hiện',
  archived_at DATETIME NULL DEFAULT NULL,
  archived_by INT UNSIGNED NULL DEFAULT NULL,
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_project_code (code),
  KEY idx_projects_archived_at (archived_at),
  CONSTRAINT fk_projects_user FOREIGN KEY (created_by) REFERENCES users(id),
  CONSTRAINT fk_projects_archived_by FOREIGN KEY (archived_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS documents (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  doc_code VARCHAR(100) NOT NULL,
  title VARCHAR(255) NOT NULL,
  stage VARCHAR(100) NOT NULL,
  discipline VARCHAR(140) NOT NULL,
  current_revision VARCHAR(80) NOT NULL DEFAULT '',
  current_status VARCHAR(100) NOT NULL DEFAULT 'Chưa nộp',
  consultant VARCHAR(190) NOT NULL DEFAULT '',
  onedrive_url TEXT NULL,
  notes TEXT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_doc_project (project_id),
  CONSTRAINT fk_documents_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS submissions (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  document_id INT UNSIGNED NOT NULL,
  revision VARCHAR(80) NOT NULL,
  submitted_at DATE NULL,
  status VARCHAR(100) NOT NULL DEFAULT 'Đã nhận',
  onedrive_url TEXT NULL,
  notes TEXT NULL,
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_submission_doc (document_id),
  CONSTRAINT fk_submissions_document FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE,
  CONSTRAINT fk_submissions_user FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS reviews (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  submission_id INT UNSIGNED NOT NULL,
  discipline VARCHAR(140) NOT NULL,
  criterion_text VARCHAR(255) NOT NULL DEFAULT '',
  reviewer VARCHAR(160) NOT NULL,
  result VARCHAR(80) NOT NULL,
  comments TEXT NULL,
  due_date DATE NULL,
  reviewed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_review_submission (submission_id),
  CONSTRAINT fk_reviews_submission FOREIGN KEY (submission_id) REFERENCES submissions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tender_scores (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  bidder VARCHAR(190) NOT NULL,
  criterion VARCHAR(255) NOT NULL,
  max_score DECIMAL(7,2) NOT NULL DEFAULT 0,
  score DECIMAL(7,2) NOT NULL DEFAULT 0,
  comment TEXT NULL,
  evaluated_by VARCHAR(160) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_tender_project (project_id),
  CONSTRAINT fk_tender_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS approvals (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  package_title VARCHAR(255) NOT NULL,
  stage VARCHAR(100) NOT NULL,
  ttr_number VARCHAR(100) NOT NULL DEFAULT '',
  ttr_date DATE NULL,
  status VARCHAR(100) NOT NULL DEFAULT 'Đang chuẩn bị TTr',
  decision_ref VARCHAR(160) NOT NULL DEFAULT '',
  decision_date DATE NULL,
  notes TEXT NULL,
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_approval_project (project_id),
  CONSTRAINT fk_approvals_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_approvals_user FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS releases (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  approval_id INT UNSIGNED NOT NULL,
  release_code VARCHAR(100) NOT NULL,
  released_at DATE NULL,
  recipients TEXT NULL,
  purpose VARCHAR(160) NOT NULL DEFAULT '',
  bundle_url TEXT NULL,
  notes TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_release_approval (approval_id),
  CONSTRAINT fk_releases_approval FOREIGN KEY (approval_id) REFERENCES approvals(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS consultant_packages (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  consultant VARCHAR(190) NOT NULL DEFAULT '',
  tor_url TEXT NULL,
  tender_schedule TEXT NULL,
  design_stages TEXT NULL,
  fee_breakdown TEXT NULL,
  award_date DATE NULL,
  contract_ref VARCHAR(140) NOT NULL DEFAULT '',
  contract_value DECIMAL(16,2) NULL,
  status VARCHAR(100) NOT NULL DEFAULT 'Chuẩn bị mời thầu',
  notes TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_package_project (project_id),
  CONSTRAINT fk_packages_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payments (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  package_id INT UNSIGNED NOT NULL,
  stage VARCHAR(100) NOT NULL,
  milestone VARCHAR(255) NOT NULL DEFAULT '',
  contract_percent DECIMAL(6,2) NULL,
  amount DECIMAL(16,2) NULL,
  product_status VARCHAR(120) NOT NULL DEFAULT '',
  request_date DATE NULL,
  status VARCHAR(100) NOT NULL DEFAULT 'Chưa đề nghị',
  notes TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_payment_package (package_id),
  CONSTRAINT fk_payments_package FOREIGN KEY (package_id) REFERENCES consultant_packages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
