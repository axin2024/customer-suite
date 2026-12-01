CREATE TABLE repair_messages (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id BIGINT UNSIGNED NOT NULL,
    ticket_id BIGINT UNSIGNED NOT NULL,
    author_id BIGINT UNSIGNED NOT NULL,
    body VARCHAR(3000) NOT NULL,
    file_name VARCHAR(180),
    media_type ENUM('image/png','image/jpeg'),
    sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin,
    file_bytes MEDIUMBLOB,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    KEY repair_thread (company_id,ticket_id,id),
    FOREIGN KEY (company_id,ticket_id) REFERENCES asset_service_cases(company_id,ticket_id),
    FOREIGN KEY (author_id) REFERENCES users(id),
    CHECK ((file_bytes IS NULL AND sha256 IS NULL AND file_name IS NULL AND media_type IS NULL)
        OR (file_bytes IS NOT NULL AND sha256 IS NOT NULL AND file_name IS NOT NULL AND media_type IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
