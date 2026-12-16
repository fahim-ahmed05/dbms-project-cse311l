<?php
/**
 * Database configuration template.
 *
 * Copy this file to config.php in the same folder and fill in the real values.
 * config.php is listed in .gitignore and must NEVER be committed.
 *
 * Both databases must live on the SAME MariaDB/MySQL server instance and use
 * InnoDB — that is what makes one transaction able to span both schemas.
 */

return [
    'db_host'    => '127.0.0.1',
    'db_port'    => 3306,
    'db_user'    => 'root',
    'db_pass'    => '',            // local XAMPP default is empty
    'db_charset' => 'utf8mb4',

    // Both databases must be on the same server instance (see AGENTS.md).
    'db_store'   => 'pos_store_db',
    'db_logs'    => 'pos_analytics_logs_db',

    'base_url'   => 'http://localhost/dbms-project-cse311l/',

    // -----------------------------------------------------------------
    // Session / sign-in hardening. Omit any key to use the default shown.
    // -----------------------------------------------------------------
    'session_idle_timeout'     => 1800,   // seconds of inactivity before sign-out
    'session_absolute_timeout' => 28800,  // hard cap on one session (8 hours)
    'login_max_attempts'       => 5,      // failed sign-ins before a lockout
    'login_lockout_seconds'    => 900,    // lockout window (15 minutes)
];
