CREATE TABLE service_visit_terms (
    company_id BIGINT UNSIGNED NOT NULL,
    agreement_id BIGINT UNSIGNED NOT NULL,
    revision INT UNSIGNED NOT NULL,
    starts_on DATE NOT NULL,
    ends_on DATE NOT NULL,
    region VARCHAR(96) NOT NULL,
    free_visits INT UNSIGNED NOT NULL,
    labor_minor BIGINT UNSIGNED NOT NULL,
    currency CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (company_id,agreement_id),
    FOREIGN KEY (company_id,agreement_id) REFERENCES agreements(company_id,id),
    CHECK (starts_on<=ends_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE service_assets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id BIGINT UNSIGNED NOT NULL,
    agreement_id BIGINT UNSIGNED NOT NULL,
    serial_no VARCHAR(96) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    region VARCHAR(96) NOT NULL,
    skill VARCHAR(64) NOT NULL,
    active_until DATE NOT NULL,
    UNIQUE KEY asset_serial (company_id,serial_no),
    UNIQUE KEY asset_company (company_id,id),
    FOREIGN KEY (company_id,agreement_id) REFERENCES service_visit_terms(company_id,agreement_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE service_portal_contacts (
    company_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    contact_id BIGINT UNSIGNED NOT NULL,
    org_admin BOOLEAN NOT NULL,
    PRIMARY KEY (company_id,user_id),
    UNIQUE KEY portal_contact (company_id,contact_id),
    FOREIGN KEY (company_id,contact_id) REFERENCES contacts(company_id,id),
    FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE service_asset_grants (
    company_id BIGINT UNSIGNED NOT NULL,
    asset_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    granted_by BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (company_id,asset_id,user_id),
    FOREIGN KEY (company_id,asset_id) REFERENCES service_assets(company_id,id),
    FOREIGN KEY (company_id,user_id) REFERENCES service_portal_contacts(company_id,user_id),
    FOREIGN KEY (granted_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE asset_service_cases (
    company_id BIGINT UNSIGNED NOT NULL,
    ticket_id BIGINT UNSIGNED NOT NULL,
    asset_id BIGINT UNSIGNED NOT NULL,
    agreement_id BIGINT UNSIGNED NOT NULL,
    contact_id BIGINT UNSIGNED NOT NULL,
    covers_labor BOOLEAN NOT NULL,
    entitlement_state ENUM('uncovered','reserved','consumed','released') NOT NULL,
    snapshot JSON NOT NULL,
    stage ENUM('received','scheduled','onsite','submitted','disputed','accepted','void') NOT NULL DEFAULT 'received',
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (company_id,ticket_id),
    KEY asset_cases (company_id,asset_id,ticket_id),
    KEY agreement_usage (company_id,agreement_id,entitlement_state),
    FOREIGN KEY (company_id,ticket_id) REFERENCES service_tickets(company_id,id),
    FOREIGN KEY (company_id,asset_id) REFERENCES service_assets(company_id,id),
    FOREIGN KEY (company_id,agreement_id) REFERENCES service_visit_terms(company_id,agreement_id),
    FOREIGN KEY (company_id,contact_id) REFERENCES contacts(company_id,id)
) ENGINE=InnoDB;
