-- Run once after the document bank and revision migrations. No financial data changed.
ALTER TABLE company_settings ADD COLUMN national_tax_id VARCHAR(100) NULL, ADD COLUMN cac_id VARCHAR(100) NULL;
ALTER TABLE quotations ADD COLUMN tax_identifiers JSON NULL;
ALTER TABLE proforma_invoices ADD COLUMN tax_identifiers JSON NULL;
ALTER TABLE invoices ADD COLUMN tax_identifiers JSON NULL;
-- NULL means legacy document; do not retrospectively change issued documents.
