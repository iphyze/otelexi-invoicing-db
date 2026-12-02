-- Compatibility fix: explicitly normalize staging text and compare identifiers byte-for-byte.
-- Run after Batch 1, with all writes paused, immediately before deploying Batch 3.
-- Backfills documents created by legacy routes since the first migration. Never reduces counters.
DROP PROCEDURE IF EXISTS otelexi_cutover_numbering;
DELIMITER $$
CREATE PROCEDURE otelexi_cutover_numbering()
BEGIN
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        DROP TEMPORARY TABLE IF EXISTS ot_numbering_seed;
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
    DROP TEMPORARY TABLE ot_numbering_seed;
    COMMIT;
END$$
DELIMITER ;
CALL otelexi_cutover_numbering();
DROP PROCEDURE IF EXISTS otelexi_cutover_numbering;
