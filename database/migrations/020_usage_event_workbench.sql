ALTER TABLE usage_attempts
    ADD event_source VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin
        GENERATED ALWAYS AS (JSON_UNQUOTE(JSON_EXTRACT(payload, '$.source'))) STORED,
    ADD source_event_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin
        GENERATED ALWAYS AS (JSON_UNQUOTE(JSON_EXTRACT(payload, '$.event_id'))) STORED,
    ADD event_occurred_at DATETIME(6)
        GENERATED ALWAYS AS (JSON_UNQUOTE(JSON_EXTRACT(payload, '$.occurred_at'))) STORED,
    ADD KEY usage_event_inbox (company_id, subscription_id, event_source, source_event_id, id),
    ADD KEY usage_occurrence_inbox (company_id, subscription_id, event_occurred_at);
