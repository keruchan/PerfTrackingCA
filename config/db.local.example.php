<?php
/**
 * Template for config/db.local.php — copy this file to config/db.local.php
 * (same folder, gitignored, never committed) and fill in this environment's
 * real database credentials. config/config.php requires it automatically
 * when present; without it, local dev falls back to XAMPP's root/no-password
 * default.
 *
 * On the live server, this file must be created directly there (via hPanel's
 * File Manager or FTP) — it is never uploaded by the deploy workflow, since
 * it's excluded from git.
 */

define('DB_HOST', 'localhost');
define('DB_NAME', '');
define('DB_USER', '');
define('DB_PASS', '');
