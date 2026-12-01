ALTER TABLE service_visit_terms ADD COLUMN subscription_id BIGINT UNSIGNED,
    ADD FOREIGN KEY (company_id,subscription_id) REFERENCES subscriptions(company_id,id);

ALTER TABLE asset_service_cases ADD COLUMN review_credit_minor BIGINT UNSIGNED NOT NULL DEFAULT 0;

CREATE TABLE field_engineers (
    company_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY(company_id,user_id),
    FOREIGN KEY(company_id) REFERENCES companies(id),
    FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE field_shifts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id BIGINT UNSIGNED NOT NULL,
    engineer_id BIGINT UNSIGNED NOT NULL,
    region VARCHAR(96) NOT NULL,
    skill VARCHAR(64) NOT NULL,
    start_at DATETIME(6) NOT NULL,
    end_at DATETIME(6) NOT NULL,
    KEY shift_search(company_id,engineer_id,start_at,end_at),
    FOREIGN KEY(company_id,engineer_id) REFERENCES field_engineers(company_id,user_id),
    CHECK(start_at<end_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE field_visits (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id BIGINT UNSIGNED NOT NULL,
    ticket_id BIGINT UNSIGNED NOT NULL,
    visit_no INT UNSIGNED NOT NULL,
    engineer_id BIGINT UNSIGNED NOT NULL,
    start_at DATETIME(6) NOT NULL,
    end_at DATETIME(6) NOT NULL,
    revisit_reason VARCHAR(400),
    checked_in_at DATETIME(6),
    checkin_place VARCHAR(180),
    submitted_at DATETIME(6),
    work_minutes INT UNSIGNED,
    work_notes VARCHAR(2000),
    parts JSON,
    labor_minor BIGINT UNSIGNED,
    parts_minor BIGINT UNSIGNED,
    accepted_at DATETIME(6),
    accepted_by BIGINT UNSIGNED,
    UNIQUE KEY visit_case_seq(company_id,ticket_id,visit_no),
    KEY engineer_schedule(company_id,engineer_id,start_at,end_at),
    FOREIGN KEY(company_id,ticket_id) REFERENCES asset_service_cases(company_id,ticket_id),
    FOREIGN KEY(company_id,engineer_id) REFERENCES field_engineers(company_id,user_id),
    FOREIGN KEY(accepted_by) REFERENCES users(id),
    CHECK(start_at<end_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE field_charges (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id BIGINT UNSIGNED NOT NULL,
    ticket_id BIGINT UNSIGNED NOT NULL,
    agreement_id BIGINT UNSIGNED NOT NULL,
    subscription_id BIGINT UNSIGNED,
    kind ENUM('charge','reversal') NOT NULL,
    original_id BIGINT UNSIGNED,
    gross_minor BIGINT NOT NULL,
    discount_minor BIGINT NOT NULL,
    amount_minor BIGINT NOT NULL,
    currency CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    detail JSON NOT NULL,
    issued_by BIGINT UNSIGNED NOT NULL,
    issued_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    billing_period CHAR(7) CHARACTER SET ascii NOT NULL,
    UNIQUE KEY field_charge_company(company_id,id),
    UNIQUE KEY field_charge_once(company_id,ticket_id,kind),
    FOREIGN KEY(company_id,ticket_id) REFERENCES asset_service_cases(company_id,ticket_id),
    FOREIGN KEY(company_id,agreement_id) REFERENCES agreements(company_id,id),
    FOREIGN KEY(company_id,subscription_id) REFERENCES subscriptions(company_id,id),
    FOREIGN KEY(company_id,original_id) REFERENCES field_charges(company_id,id),
    FOREIGN KEY(issued_by) REFERENCES users(id),
    CHECK(amount_minor=gross_minor-discount_minor)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE service_duty_supervisors (
    company_id BIGINT UNSIGNED NOT NULL,
    queue_id BIGINT UNSIGNED NOT NULL,
    supervisor_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY(company_id,queue_id),
    FOREIGN KEY(company_id,queue_id) REFERENCES service_queues(company_id,id),
    FOREIGN KEY(supervisor_id) REFERENCES users(id)
) ENGINE=InnoDB;

ALTER TABLE service_escalations ADD COLUMN supervisor_id BIGINT UNSIGNED,
    ADD FOREIGN KEY(supervisor_id) REFERENCES users(id);

CREATE TABLE field_renewal_reviews (
    company_id BIGINT UNSIGNED NOT NULL,
    renewal_id BIGINT UNSIGNED NOT NULL,
    snapshot JSON NOT NULL,
    attached_by BIGINT UNSIGNED NOT NULL,
    attached_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY(company_id,renewal_id),
    FOREIGN KEY(company_id,renewal_id) REFERENCES renewals(company_id,id),
    FOREIGN KEY(attached_by) REFERENCES users(id)
) ENGINE=InnoDB;

ALTER TABLE subscription_statement_lines MODIFY kind ENUM('fixed','overage','adjustment','field_service') NOT NULL;
