-- Otelexi | ONE-OFF invoice cleanup, based on the 26 November 2026 dump.
-- MySQL 8.0.42. Run in the selected Otelexi database via phpMyAdmin Import.
-- BACK UP FIRST. Stop app writes, scheduled jobs and payment webhooks during execution.
-- Requires CREATE ROUTINE / EXECUTE / ALTER ROUTINE privileges.
-- Scope: exactly the two invoices in the supplied snapshot. If invoice-related
-- state has changed, abort instead of assuming how much stock to restore.
-- Keep all products, clients, categories, quotations, proformas and independent
-- stock adjustments. Keep document numbering and historical audit/mail tracking.
-- INV/2026/002 was emailed: do not reuse that number.

DROP PROCEDURE IF EXISTS otelexi_reset_invoices_20261126;
DELIMITER $$
CREATE PROCEDURE otelexi_reset_invoices_20261126()
main: BEGIN
    DECLARE v_count INT DEFAULT 0;
    DECLARE v_net DECIMAL(15,2) DEFAULT 0.00;
    DECLARE v_stock DECIMAL(10,2);
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    START TRANSACTION;

    SELECT COUNT(*) INTO v_count FROM invoices;
    IF v_count = 0 THEN
        COMMIT;
        SELECT 'No invoices to remove; no changes made.' AS result;
        LEAVE main;
    END IF;

    -- Confirm the invoice identities, lineage and stock state are as reviewed.
    IF v_count <> 2 OR
       (SELECT COUNT(*) FROM invoices
        WHERE id = 1 AND invoice_number = 'INV/2026/001'
          AND status = 'draft' AND stock_deducted = 0
          AND quotation_id = 1 AND proforma_id IS NULL) <> 1 OR
       (SELECT COUNT(*) FROM invoices
        WHERE id = 2 AND invoice_number = 'INV/2026/002'
          AND status = 'reversed' AND stock_deducted = 1
          AND quotation_id IS NULL AND proforma_id IS NULL) <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice state differs from reviewed snapshot; reset aborted.';
    END IF;

    -- The dump has no financial/delivery/portal dependencies. Do not erase
    -- subsequently recorded payments or other new financial activity silently.
    IF EXISTS (SELECT 1 FROM payments)
       OR EXISTS (SELECT 1 FROM payment_receipts)
       OR EXISTS (SELECT 1 FROM payment_links)
       OR EXISTS (SELECT 1 FROM credit_notes)
       OR EXISTS (SELECT 1 FROM refunds)
       OR EXISTS (SELECT 1 FROM delivery_notes)
       OR EXISTS (SELECT 1 FROM delivery_note_items)
       OR EXISTS (SELECT 1 FROM customer_portal_links)
       OR EXISTS (SELECT 1 FROM invoice_reminder_logs)
       OR EXISTS (SELECT 1 FROM invoices WHERE amount_paid <> 0 OR credited_amount <> 0 OR refunded_amount <> 0) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'New invoice dependencies detected; reset aborted for review.';
    END IF;

    -- Verify the complete invoice-related movement history: one deduction
    -- followed by one restoration for the same product and invoice.
    IF (SELECT COUNT(*) FROM stock_movements WHERE reference_type IN ('invoice','invoice_reversal','credit_note')) <> 2 OR
       (SELECT COUNT(*) FROM stock_movements WHERE id = 1 AND reference_type = 'invoice' AND reference_id = 2 AND product_id = 195 AND movement_type = 'out' AND quantity = 1.00) <> 1 OR
       (SELECT COUNT(*) FROM stock_movements WHERE id = 2 AND reference_type = 'invoice_reversal' AND reference_id = 2 AND product_id = 195 AND movement_type = 'in' AND quantity = 1.00) <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice stock movements changed; reset aborted for reconciliation.';
    END IF;

    SELECT SUM(CASE movement_type WHEN 'in' THEN quantity WHEN 'out' THEN -quantity ELSE 0 END)
      INTO v_net FROM stock_movements WHERE id IN (1,2);
    IF v_net IS NULL OR v_net <> 0.00 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Unexpected net stock effect; reset aborted.';
    END IF;

    SELECT stock_quantity INTO v_stock FROM products WHERE id = 195 FOR UPDATE;
    IF v_stock IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Expected product missing; reset aborted.';
    END IF;

    -- Original quotation was converted directly from draft (activity log 364).
    -- Keep the quotation and its items, and make it usable again.
    IF (SELECT COUNT(*) FROM quotations WHERE id = 1 AND quotation_number = 'QUO/2026/001' AND status = 'converted') <> 1 OR
       EXISTS (SELECT 1 FROM proforma_invoices WHERE quotation_id = 1) OR
       NOT EXISTS (SELECT 1 FROM activity_log WHERE id = 364 AND action = 'quotation.converted_to_invoice' AND model_type = 'Quotation' AND model_id = 1 AND description LIKE '%from draft to invoice INV/2026/001%') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Quotation lineage differs from reviewed snapshot; reset aborted.';
    END IF;

    -- Net stock effect = 0. NO UPDATE of products is required or desirable.
    -- Preserve later product edits, stock counts and independent movements.
    DELETE FROM stock_movements WHERE id IN (1,2);
    IF ROW_COUNT() <> 2 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Unexpected stock movement deletion count.';
    END IF;

    -- Clear live invoice notification links and operational document email logs.
    -- Preserve the audit trail and mail_dispatches / mail_delivery_events.
    DELETE FROM notifications WHERE model_type = 'Invoice' AND model_id IN (1,2);
    DELETE FROM document_email_logs WHERE document_type = 'invoice' AND document_id IN (1,2);
    DELETE FROM invoice_items WHERE invoice_id IN (1,2);
    DELETE FROM invoices WHERE id IN (1,2);
    IF ROW_COUNT() <> 2 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Unexpected invoice deletion count.';
    END IF;

    UPDATE quotations SET status = 'draft' WHERE id = 1 AND status = 'converted';
    IF ROW_COUNT() <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Unable to restore source quotation.';
    END IF;

    IF EXISTS (SELECT 1 FROM invoices) OR EXISTS (SELECT 1 FROM invoice_items)
       OR NOT EXISTS (SELECT 1 FROM products WHERE id = 195 AND stock_quantity = v_stock) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Post-reset verification failed.';
    END IF;

    INSERT INTO activity_log (user_id, action, model_type, model_id, description, properties)
    VALUES (NULL, 'invoice.reset_migration', 'System', NULL,
        'One-off invoice cleanup: INV/2026/001 and INV/2026/002 removed; source quotation restored to draft; no stock adjustment required.',
        JSON_OBJECT('invoice_ids', JSON_ARRAY(1,2), 'quotation_id', 1, 'stock_product_id', 195,
                    'stock_before', v_stock, 'stock_after', v_stock, 'net_stock_effect', v_net));

    COMMIT;
    SELECT 'Invoice reset completed' AS result, 2 AS invoices_removed,
           v_net AS net_stock_effect, v_stock AS product_195_stock_before,
           v_stock AS product_195_stock_after;
END$$
DELIMITER ;

CALL otelexi_reset_invoices_20261126();
DROP PROCEDURE IF EXISTS otelexi_reset_invoices_20261126;

-- Read-only verification. Next invoice number remains INV/2026/003 if
-- created in 2026 and the existing invoice sequence remains at 2.
SELECT COUNT(*) AS remaining_invoices FROM invoices;
SELECT COUNT(*) AS remaining_invoice_items FROM invoice_items;
SELECT COUNT(*) AS remaining_invoice_stock_movements FROM stock_movements
 WHERE reference_type IN ('invoice','invoice_reversal','credit_note');
SELECT id, sku, name, stock_quantity FROM products WHERE id = 195;
SELECT id, quotation_number, status FROM quotations WHERE id = 1;
SELECT doc_type, year, last_sequence FROM document_number_sequences WHERE doc_type = 'invoice';
