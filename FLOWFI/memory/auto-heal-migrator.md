---
name: auto-heal-migrator
description: Added auto-heal logic in flowfi_run_migrations() to detect and add missing `is_super` column to admins table when schema is at v4+. Fixes "Unknown column 'is_super'" error on drifted databases.
metadata:
  type: project
---

Added auto-heal in src/Install/Migrator.php:371-382. When schema version >= FLOWFI_SCHEMA_VERSION (4), the migrator now checks if `is_super` column exists in `admins` table and automatically adds it via ALTER TABLE if missing. This resolves the SQLSTATE[42S22]: Column not found: 1054 error blocking password reset and admin login on databases that have fallen out of sync with the expected schema.