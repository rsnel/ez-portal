-- column used by set_employee_token(): tokens with access_limited = 1 are
-- never used to sync (IF NOT EXISTS: harmless if you already added it)
ALTER TABLE `access`
  ADD COLUMN IF NOT EXISTS `access_limited` tinyint(1) NOT NULL DEFAULT 0;
