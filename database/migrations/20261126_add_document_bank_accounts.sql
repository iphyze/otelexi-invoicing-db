-- Run once, before deploying the PHP/React patch. Back up first.
-- Existing invoice/proforma bank details are frozen from current settings;
-- existing quotations remain hidden (their previous design had no bank section).
ALTER TABLE company_settings ADD COLUMN additional_bank_accounts JSON NULL;
ALTER TABLE invoices ADD COLUMN bank_details JSON NULL;
ALTER TABLE proforma_invoices ADD COLUMN bank_details JSON NULL;
ALTER TABLE quotations ADD COLUMN bank_details JSON NULL;
UPDATE company_settings SET additional_bank_accounts = JSON_ARRAY(), updated_at = updated_at WHERE additional_bank_accounts IS NULL;
SET @legacy_bank = COALESCE((SELECT CASE WHEN TRIM(COALESCE(bank_name,'')) <> '' AND TRIM(COALESCE(account_name,'')) <> '' AND TRIM(COALESCE(account_number,'')) <> '' THEN JSON_OBJECT('id','default','bank_name',bank_name,'account_name',account_name,'account_number',account_number,'bank_branch',COALESCE(bank_branch,'')) ELSE JSON_OBJECT() END FROM company_settings ORDER BY id LIMIT 1), JSON_OBJECT());
UPDATE invoices SET bank_details = @legacy_bank, updated_at = updated_at WHERE bank_details IS NULL;
UPDATE proforma_invoices SET bank_details = @legacy_bank, updated_at = updated_at WHERE bank_details IS NULL;
UPDATE quotations SET bank_details = JSON_OBJECT(), updated_at = updated_at WHERE bank_details IS NULL;
