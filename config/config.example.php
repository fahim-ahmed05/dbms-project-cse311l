<?php
/**
 * Database configuration template.
 *
 * Copy this file to config.php in the same folder and fill in the real values.
 * config.php is listed in .gitignore and must NEVER be committed.
 *
 * Both databases must live on the SAME MariaDB/MySQL server instance.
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
];
