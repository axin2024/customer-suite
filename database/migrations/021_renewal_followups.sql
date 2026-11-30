ALTER TABLE subscription_statements ADD COLUMN due_on DATE NULL AFTER locked_at;
UPDATE subscription_statements SET due_on=DATE(locked_at)+INTERVAL 30 DAY WHERE state='locked';
ALTER TABLE subscription_renewals ADD UNIQUE KEY renewal_company_id (company_id,id), ADD COLUMN closed_at DATETIME(6) NULL;

CREATE TABLE renewal_followup_locks (
    company_id BIGINT UNSIGNED PRIMARY KEY,
    FOREIGN KEY (company_id) REFERENCES companies(id)
) ENGINE=InnoDB;

CREATE TABLE renewal_followup_rules (
    company_id BIGINT UNSIGNED NOT NULL,
    code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    draft_revision INT UNSIGNED NOT NULL,
    published_revision INT UNSIGNED,
    PRIMARY KEY (company_id,code),
    FOREIGN KEY (company_id) REFERENCES companies(id)
) ENGINE=InnoDB;

CREATE TABLE renewal_followup_revisions (
    company_id BIGINT UNSIGNED NOT NULL,
    code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    revision INT UNSIGNED NOT NULL,
    settings JSON NOT NULL,
    author_id BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED,
    published_at DATETIME(6),
    PRIMARY KEY (company_id,code,revision),
    FOREIGN KEY (company_id,code) REFERENCES renewal_followup_rules(company_id,code),
    FOREIGN KEY (author_id) REFERENCES users(id),
    FOREIGN KEY (approved_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE renewal_followup_sequences (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id BIGINT UNSIGNED NOT NULL,
    subscription_id BIGINT UNSIGNED NOT NULL,
    renewal_id BIGINT UNSIGNED NOT NULL,
    term_end DATE NOT NULL,
    rule_code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    rule_revision INT UNSIGNED NOT NULL,
    evidence JSON NOT NULL,
    forecast_minor BIGINT UNSIGNED NOT NULL,
    currency CHAR(3) CHARACTER SET ascii NOT NULL,
    state ENUM('running','paused','takeover','closed','finished','suppressed') NOT NULL DEFAULT 'running',
    reason VARCHAR(400),
    started_at DATETIME(6) NOT NULL,
    changed_at DATETIME(6) NOT NULL,
    UNIQUE KEY followup_cycle (company_id,subscription_id,term_end),
    UNIQUE KEY followup_company_id (company_id,id),
    KEY followup_case (company_id,renewal_id,id),
    FOREIGN KEY (company_id,subscription_id) REFERENCES subscriptions(company_id,id),
    FOREIGN KEY (company_id,renewal_id) REFERENCES subscription_renewals(company_id,id),
    FOREIGN KEY (company_id,rule_code,rule_revision) REFERENCES renewal_followup_revisions(company_id,code,revision)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE renewal_followup_steps (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id BIGINT UNSIGNED NOT NULL,
    sequence_id BIGINT UNSIGNED NOT NULL,
    position SMALLINT UNSIGNED NOT NULL,
    channel ENUM('email','task') NOT NULL,
    state ENUM('pending','unconfirmed','delivered','task','cancelled') NOT NULL DEFAULT 'pending',
    request_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    scheduled_at DATETIME(6) NOT NULL,
    next_check_at DATETIME(6),
    confirmed_at DATETIME(6),
    provider_ref VARCHAR(160) CHARACTER SET ascii COLLATE ascii_bin,
    recipient_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin,
    reason VARCHAR(400),
    UNIQUE KEY followup_step (company_id,sequence_id,position),
    UNIQUE KEY followup_step_company_id (company_id,id),
    UNIQUE KEY followup_request (request_key),
    KEY followup_due (company_id,state,scheduled_at,id),
    KEY followup_check_due (company_id,state,next_check_at,id),
    FOREIGN KEY (company_id,sequence_id) REFERENCES renewal_followup_sequences(company_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE renewal_followup_replies (
    company_id BIGINT UNSIGNED NOT NULL,
    step_id BIGINT UNSIGNED NOT NULL,
    event_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    occurred_at DATETIME(6) NOT NULL,
    received_at DATETIME(6) NOT NULL,
    PRIMARY KEY (company_id,event_id),
    KEY followup_reply_step (company_id,step_id,occurred_at),
    FOREIGN KEY (company_id,step_id) REFERENCES renewal_followup_steps(company_id,id)
) ENGINE=InnoDB;

CREATE TABLE renewal_followup_tasks (
    company_id BIGINT UNSIGNED NOT NULL,
    sequence_id BIGINT UNSIGNED NOT NULL,
    position SMALLINT UNSIGNED NOT NULL COMMENT 'Zero identifies the single takeover task',
    title VARCHAR(160) NOT NULL,
    body VARCHAR(2400) NOT NULL,
    opened_at DATETIME(6) NOT NULL,
    closed_at DATETIME(6),
    PRIMARY KEY (company_id,sequence_id,position),
    FOREIGN KEY (company_id,sequence_id) REFERENCES renewal_followup_sequences(company_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
