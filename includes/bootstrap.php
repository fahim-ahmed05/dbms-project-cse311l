<?php
/**
 * Single include for every page: helpers, config, two-database connection
 * layer, auth/CSRF helpers and the session.
 *
 * Owner: Fahim Ahmed.
 *
 * Order matters:
 *   1. helpers.php   — config loading, base_url(), flash(), e()
 *   2. db.php        — db_store() / db_logs() / db_transaction()
 *   3. auth.php      — session, roles, CSRF, brute-force protection
 *   4. session start — needs auth_settings(), so it runs after auth.php
 *   5. timeout check — signs out idle/expired sessions before any page runs
 */

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';

// Keep PHP date()/time() and SQL NOW() on the same timezone before any page
// logic runs.
db_sync_timezone();

auth_start_session();
auth_check_timeout();
