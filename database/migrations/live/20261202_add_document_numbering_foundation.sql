-- Compatibility fix: explicitly normalize staging text and compare identifiers byte-for-byte.
-- Otelexi / Document numbering / Batch 1. MySQL 8 / InnoDB.
-- Back up first. Pause application writes and scheduled jobs before running.
-- Additive only: no existing number, document or financial record is rewritten.
-- Company counters remain authoritative for legacy routes until Batch 3.
-- Never run the old test-document numbering reset migrations after this migration.

CREATE TABLE IF NOT EXISTS document_numbering_codes (
    code VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    client_id INT NOT NULL,
    is_current TINYINT(1) NOT NULL DEFAULT 1,
    current_client_id INT GENERATED ALWAYS AS (CASE WHEN is_current = 1 THEN client_id ELSE NULL END) STORED,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (code),
    UNIQUE KEY uk_numbering_current_client (current_client_id),
    KEY idx_numbering_code_client (client_id),
    CHECK (is_current IN (0,1)),
    CHECK (client_id > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS document_numbering_profiles (
    client_id INT NOT NULL,
    doc_type ENUM('quotation','proforma','invoice') NOT NULL,
    mode ENUM('standard','custom') NOT NULL DEFAULT 'standard',
    rollover ENUM('annual','continuous') NOT NULL DEFAULT 'annual',
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (client_id, doc_type),
    CHECK (client_id > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- scope_id = 0 is the company-wide floor; otherwise the immutable client ID.
-- period_year = 0 means continuous numbering; annual counters use the issue year.
-- last_sequence is a high-water mark (allocated or explicitly reserved/skipped).
CREATE TABLE IF NOT EXISTS document_numbering_sequences (
    scope_id INT NOT NULL,
    doc_type ENUM('quotation','proforma','invoice') NOT NULL,
    period_year SMALLINT UNSIGNED NOT NULL,
    last_sequence INT NOT NULL DEFAULT 0,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (scope_id, doc_type, period_year),
    CHECK (scope_id >= 0),
    CHECK (period_year = 0 OR period_year BETWEEN 1901 AND 2155),
    CHECK (scope_id <> 0 OR period_year <> 0),
    CHECK (last_sequence >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Permanent reservations; intentionally no FK to mutable/deletable business records.
-- Keep client IDs and their historical code reservations even after client deletion.
CREATE TABLE IF NOT EXISTS document_numbering_history (
    document_number VARCHAR(50) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    doc_type ENUM('quotation','proforma','invoice') NOT NULL,
    client_id INT NOT NULL,
    scope_id INT NOT NULL,
    client_code VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NULL,
    issue_year SMALLINT UNSIGNED NOT NULL,
    period_year SMALLINT UNSIGNED NOT NULL,
    sequence_no INT NOT NULL,
    source ENUM('legacy','allocated') NOT NULL,
    allocated_by INT NULL,
    allocated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (document_number),
    UNIQUE KEY uk_numbering_series_slot (scope_id, doc_type, period_year, sequence_no),
    KEY idx_numbering_history_client (client_id, doc_type, allocated_at),
    CHECK (sequence_no > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The data phase is transactional. A nonstandard legacy number or a duplicate
-- sequence slot must be reconciled explicitly rather than guessed at.
-- Known allocated documents are skipped on rerun; counters never decrease.
-- Run only if required by deployment instructions, with writes paused.
DROP PROCEDURE IF EXISTS otelexi_seed_document_numbering;
DELIMITER $$
CREATE PROCEDURE otelexi_seed_document_numbering()
BEGIN
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        DROP TEMPORARY TABLE IF EXISTS ot_numbering_seed;
        DROP TEMPORARY TABLE IF EXISTS ot_numbering_full_profiles;
        RESIGNAL;
    END;
    START TRANSACTION;
    -- Explicit temporary-table collation: do not inherit the live database default.
    DROP TEMPORARY TABLE IF EXISTS ot_numbering_seed;
    CREATE TEMPORARY TABLE ot_numbering_seed (
        doc_type VARCHAR(16) NOT NULL, prefix VARCHAR(3) NOT NULL,
        document_number VARCHAR(50) NOT NULL, client_id INT NOT NULL,
        created_by INT NULL, created_at TIMESTAMP NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    INSERT INTO ot_numbering_seed
    SELECT 'quotation','QUO',CONVERT(quotation_number USING utf8mb4) COLLATE utf8mb4_bin,client_id,created_by,created_at FROM quotations
    UNION ALL SELECT 'proforma','PRO',CONVERT(proforma_number USING utf8mb4) COLLATE utf8mb4_bin,client_id,created_by,created_at FROM proforma_invoices
    UNION ALL SELECT 'invoice','INV',CONVERT(invoice_number USING utf8mb4) COLLATE utf8mb4_bin,client_id,created_by,created_at FROM invoices;
    IF EXISTS (SELECT 1 FROM ot_numbering_seed s JOIN document_numbering_history h
        ON BINARY h.document_number=BINARY s.document_number
        WHERE CAST(h.doc_type AS BINARY) <> CAST(s.doc_type AS BINARY) OR (h.scope_id<>0 AND (h.scope_id<>s.client_id OR h.client_id<>s.client_id))) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Existing document conflicts with its numbering reservation.';
    END IF;
    DELETE s FROM ot_numbering_seed s JOIN document_numbering_history h
        ON BINARY h.document_number=BINARY s.document_number;
    IF EXISTS (SELECT 1 FROM ot_numbering_seed WHERE BINARY SUBSTRING_INDEX(document_number,'/',1) <> BINARY prefix
        OR CONVERT(document_number USING utf8mb4) COLLATE utf8mb4_bin NOT REGEXP
           (CONVERT(CONCAT('^',prefix,'/[0-9]{4}/[0-9]{3,10}$') USING utf8mb4) COLLATE utf8mb4_bin)
        OR CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(document_number,'/',2),'/',-1) AS UNSIGNED) NOT BETWEEN 1901 AND 2155
        OR CAST(SUBSTRING_INDEX(document_number,'/',-1) AS UNSIGNED) NOT BETWEEN 1 AND 2147483647) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unexpected legacy document number; reconcile before numbering migration.';
    END IF;
    -- Preserve historical allocations for documents that still exist.
    INSERT INTO document_numbering_history
        (document_number,doc_type,client_id,scope_id,client_code,issue_year,period_year,sequence_no,source,allocated_by,allocated_at)
    SELECT s.document_number,s.doc_type,s.client_id,0,NULL,
        CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(s.document_number,'/',2),'/',-1) AS UNSIGNED),
        CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(s.document_number,'/',2),'/',-1) AS UNSIGNED),
        CAST(SUBSTRING_INDEX(s.document_number,'/',-1) AS UNSIGNED),'legacy',s.created_by,s.created_at
    FROM ot_numbering_seed s
    WHERE NOT EXISTS (SELECT 1 FROM document_numbering_history h WHERE BINARY h.document_number=BINARY s.document_number);
    -- Use the greatest of existing visible numbers and the old high-water mark.
    INSERT INTO document_number_sequences (doc_type,year,last_sequence)
    SELECT h.doc_type,h.period_year,MAX(h.sequence_no) FROM document_numbering_history h
    WHERE h.scope_id=0 GROUP BY h.doc_type,h.period_year
    ON DUPLICATE KEY UPDATE last_sequence=GREATEST(document_number_sequences.last_sequence,VALUES(last_sequence));
    INSERT INTO document_numbering_sequences (scope_id,doc_type,period_year,last_sequence)
    SELECT 0,doc_type,year,last_sequence FROM document_number_sequences
    WHERE doc_type IN ('quotation','proforma','invoice')
    ON DUPLICATE KEY UPDATE last_sequence=GREATEST(document_numbering_sequences.last_sequence,VALUES(last_sequence));
    -- Preserve existing unrestricted custom recovery accounts; no extra grants
    -- to restricted custom profiles or to other role templates.
    DROP TEMPORARY TABLE IF EXISTS ot_numbering_full_profiles;
    CREATE TEMPORARY TABLE ot_numbering_full_profiles (user_id INT PRIMARY KEY) ENGINE=InnoDB;
    INSERT INTO ot_numbering_full_profiles
    SELECT pp.user_id FROM app_user_permission_profiles pp
    WHERE NOT EXISTS (SELECT 1 FROM app_permissions p WHERE NOT EXISTS
        (SELECT 1 FROM app_user_permissions up WHERE up.user_id=pp.user_id AND CAST(up.permission_key AS BINARY)=CAST(p.permission_key AS BINARY)));
    INSERT IGNORE INTO app_permissions (permission_key,module_key,module_label,action_label) VALUES
      ('document_numbering.view','document_numbering','Document numbering','View numbering configuration'),
      ('document_numbering.configure','document_numbering','Document numbering','Configure numbering methods and rollover'),
      ('document_numbering.advance_sequence','document_numbering','Document numbering','Advance next sequence number'),
      ('document_numbering.change_code','document_numbering','Document numbering','Change client reference code'),
      ('document_numbering.view_history','document_numbering','Document numbering','View numbering history');
    INSERT IGNORE INTO app_role_permissions (role,permission_key)
    SELECT 'super_admin',permission_key FROM app_permissions WHERE module_key='document_numbering';
    INSERT IGNORE INTO app_user_permissions (user_id,permission_key)
    SELECT f.user_id,p.permission_key FROM ot_numbering_full_profiles f CROSS JOIN app_permissions p
    WHERE p.module_key='document_numbering';
    DROP TEMPORARY TABLE ot_numbering_seed;
    DROP TEMPORARY TABLE ot_numbering_full_profiles;
    COMMIT;
END$$
DELIMITER ;
CALL otelexi_seed_document_numbering();
DROP PROCEDURE otelexi_seed_document_numbering;
