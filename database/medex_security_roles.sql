-- ============================================================================
-- MedEx Olongapo — database roles and privileges (least privilege)
-- Rubric: "Security & Transaction Control — roles, privileges"
--
-- Run as the MySQL root/admin user (e.g. XAMPP: mysql -u root < this file).
-- Works on MySQL 8.0+ and MariaDB 10.4+.
-- CHANGE THE PASSWORDS BELOW before using this outside your own computer.
--
-- Managed hosts (e.g. Sevalla) may not allow CREATE USER / CREATE ROLE; there,
-- use the one database user the host gives you and keep this file as documentation.
-- ============================================================================

-- ---------------------------------------------------------------------------
-- 1. Roles (groups of privileges)
-- ---------------------------------------------------------------------------
CREATE ROLE IF NOT EXISTS 'medex_app_role';       -- the PHP API: read/write data, no schema changes
CREATE ROLE IF NOT EXISTS 'medex_readonly_role';  -- reports / panel inspection: SELECT only
CREATE ROLE IF NOT EXISTS 'medex_backup_role';    -- mysqldump: read + lock for consistent backups
CREATE ROLE IF NOT EXISTS 'medex_dba_role';       -- schema owner: migrations and views

-- The app may read and change rows, but cannot DROP/ALTER tables or create users.
GRANT SELECT, INSERT, UPDATE, DELETE ON `medex_olongapo`.* TO 'medex_app_role';
-- It may run the escalation job and the schema bootstrap for its own tables.
GRANT CREATE, INDEX, REFERENCES ON `medex_olongapo`.* TO 'medex_app_role';

GRANT SELECT, SHOW VIEW ON `medex_olongapo`.* TO 'medex_readonly_role';

GRANT SELECT, SHOW VIEW, LOCK TABLES, EVENT, TRIGGER ON `medex_olongapo`.* TO 'medex_backup_role';

GRANT ALL PRIVILEGES ON `medex_olongapo`.* TO 'medex_dba_role';

-- ---------------------------------------------------------------------------
-- 2. Accounts that use those roles
-- ---------------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'medex_app'@'localhost'      IDENTIFIED BY 'Change_Me_App_2026!';
CREATE USER IF NOT EXISTS 'medex_reports'@'localhost'  IDENTIFIED BY 'Change_Me_Reports_2026!';
CREATE USER IF NOT EXISTS 'medex_backup'@'localhost'   IDENTIFIED BY 'Change_Me_Backup_2026!';

GRANT 'medex_app_role'      TO 'medex_app'@'localhost';
GRANT 'medex_readonly_role' TO 'medex_reports'@'localhost';
GRANT 'medex_backup_role'   TO 'medex_backup'@'localhost';

-- Activate the role automatically when each account logs in.
SET DEFAULT ROLE 'medex_app_role'      FOR 'medex_app'@'localhost';
SET DEFAULT ROLE 'medex_readonly_role' FOR 'medex_reports'@'localhost';
SET DEFAULT ROLE 'medex_backup_role'   FOR 'medex_backup'@'localhost';

FLUSH PRIVILEGES;

-- ---------------------------------------------------------------------------
-- 3. How to check (for the demo)
-- ---------------------------------------------------------------------------
-- SHOW GRANTS FOR 'medex_app'@'localhost';
-- SHOW GRANTS FOR 'medex_app_role';
-- Logged in as medex_reports, this must FAIL (read-only):
--   DELETE FROM medex_olongapo.notifications;   -- ERROR 1142: DELETE command denied
--
-- To make the PHP API use the least-privilege account, set in .env:
--   MYSQL_USER="medex_app"
--   MYSQL_PASSWORD="Change_Me_App_2026!"
