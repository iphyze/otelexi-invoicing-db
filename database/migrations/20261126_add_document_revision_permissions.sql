-- Run once after all preceding permission migrations, while application writes are paused.
-- Existing full custom recovery accounts stay unrestricted. Restricted custom grants are unchanged.
START TRANSACTION;
CREATE TEMPORARY TABLE revision_full_profiles (user_id INT PRIMARY KEY);
INSERT INTO revision_full_profiles (user_id)
SELECT pp.user_id FROM app_user_permission_profiles pp
WHERE NOT EXISTS (SELECT 1 FROM app_permissions p WHERE NOT EXISTS
  (SELECT 1 FROM app_user_permissions up WHERE up.user_id=pp.user_id AND up.permission_key=p.permission_key));
INSERT IGNORE INTO app_permissions (permission_key,module_key,module_label,action_label) VALUES
('invoices.reopen','invoices','Invoices','Return to draft / modify issued invoice'),
('proformas.reopen','proformas','Proforma invoices','Return to draft / modify issued proforma');
UPDATE app_permissions SET action_label='Return to draft / modify issued quotation' WHERE permission_key='quotations.reopen';
INSERT IGNORE INTO app_role_permissions (role,permission_key) VALUES ('super_admin','invoices.reopen'),('super_admin','proformas.reopen');
INSERT IGNORE INTO app_user_permissions (user_id,permission_key)
SELECT user_id,'invoices.reopen' FROM revision_full_profiles;
INSERT IGNORE INTO app_user_permissions (user_id,permission_key)
SELECT user_id,'proformas.reopen' FROM revision_full_profiles;
DROP TEMPORARY TABLE revision_full_profiles;
COMMIT;
