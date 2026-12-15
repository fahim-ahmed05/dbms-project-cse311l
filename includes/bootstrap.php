<?php
/**
 * Single include for every page: helpers, config, two-DB connection layer,
 * auth/CSRF helpers and the session.
 */

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';

auth_start_session();
