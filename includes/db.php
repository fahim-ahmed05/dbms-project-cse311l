<?php
/**
 * Two-database connection layer (PDO, prepared statements only).
 *
 * Owner: Fahim Ahmed.
 *
 * The application talks to two schemas that live on the SAME MariaDB/MySQL
 * server instance (AGENTS.md §5 rule 8):
 *
 *   pos_store_db          -> db_store()  operational data (users, products, sales)
 *   pos_analytics_logs_db -> db_logs()   append-only audit / report data
 *
 * Both handles are separate PDO connections opened with identical credentials,
 * so either one can reach the other schema with a database-qualified name
 * (e.g. `pos_analytics_logs_db.stock_audit_logs`). That is what lets the
 * database triggers and `sp_confirm_kiosk_order` update both databases
 * atomically.
 *
 * PDO::ATTR_EMULATE_PREPARES is disabled, so every bound value is sent to the
 * server as data — a string parameter can never be spliced into SQL as code.
 */

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * Connection pool. Returned by reference so db_disconnect_all() can drop the
 * handles (the test runner uses that to prove both schemas stay reachable).
 *
 * @return array<string, PDO>
 */
function &db_pool(): array
{
    static $pool = [];
    return $pool;
}

/**
 * Normalised, validated database settings. Computed once per request.
 *
 * @return array{host:string,port:int,user:string,pass:string,charset:string,store:string,logs:string}
 */
function db_config(): array
{
    static $settings = null;

    if ($settings !== null) {
        return $settings;
    }

    $config = app_config();

    foreach (['db_host', 'db_user', 'db_store', 'db_logs'] as $key) {
        if (!isset($config[$key]) || (string)$config[$key] === '') {
            throw new RuntimeException(
                'Database configuration is incomplete: "' . $key . '" is missing in config/config.php.'
            );
        }
    }

    $charset = (string)($config['db_charset'] ?? 'utf8mb4');
    if (!preg_match('/^[A-Za-z0-9_]+$/', $charset)) {
        $charset = 'utf8mb4';
    }

    $settings = [
        'host'    => (string)$config['db_host'],
        'port'    => (int)($config['db_port'] ?? 3306),
        'user'    => (string)$config['db_user'],
        'pass'    => (string)($config['db_pass'] ?? ''),
        'charset' => $charset,
        'store'   => (string)$config['db_store'],
        'logs'    => (string)$config['db_logs'],
    ];

    return $settings;
}

/**
 * Open (and cache) a connection to one of the two databases.
 *
 * @param string $role 'store' or 'logs'
 */
function db_connection(string $role = 'store'): PDO
{
    $settings = db_config();

    if (!array_key_exists($role, $settings)) {
        throw new InvalidArgumentException('Unknown database role: ' . $role);
    }

    $pool = &db_pool();
    if (isset($pool[$role]) && $pool[$role] instanceof PDO) {
        return $pool[$role];
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $settings['host'],
        $settings['port'],
        $settings[$role],
        $settings['charset']
    );

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_STRINGIFY_FETCHES  => false,
        PDO::ATTR_PERSISTENT         => false,
    ];

    try {
        $pdo = new PDO($dsn, $settings['user'], $settings['pass'], $options);
    } catch (PDOException $e) {
        // Never surface credentials or the raw DSN in the browser.
        throw new RuntimeException(
            'Cannot connect to ' . $settings[$role] . '. Check that MariaDB is running and that '
            . 'config/config.php holds the right credentials.',
            0,
            $e
        );
    }

    // Strict mode means a bad column value fails loudly instead of silently
    // truncating stock quantities or prices.
    try {
        $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
    } catch (PDOException $ignored) {
        // Older servers may reject the mode; the connection is still usable.
    }

    $pool[$role] = $pdo;

    return $pdo;
}

/**
 * Match PHP's timezone to the database server's clock.
 *
 * Pages mix PHP dates (session expiry, filters, "today") with SQL NOW() /
 * CURDATE(). If php.ini's date.timezone differs from the OS/DB timezone those
 * values drift apart, so kiosk sessions can look expired the moment they are
 * created. Keeping both clocks on the same offset avoids that.
 */
function db_sync_timezone(): void
{
    static $done = false;
    if ($done) {
        return;
    }

    try {
        $pdo = db_connection('store');
        $zone = trim((string)$pdo->query('SELECT @@system_time_zone')->fetchColumn());

        if ($zone !== '' && in_array($zone, timezone_identifiers_list(), true)) {
            date_default_timezone_set($zone);
        } else {
            // Windows may report a non-IANA zone name; fall back to an IANA
            // zone that has the same UTC offset.
            $offset = (string)$pdo->query('SELECT TIMEDIFF(NOW(), UTC_TIMESTAMP())')->fetchColumn();
            if (preg_match('/^(-?)(\d{2}):(\d{2})/', $offset, $m) === 1) {
                $seconds = ((int)$m[2] * 3600 + (int)$m[3] * 60) * ($m[1] === '-' ? -1 : 1);
                $fallback = timezone_name_from_abbr('', $seconds, 0);
                if ($fallback !== false) {
                    date_default_timezone_set($fallback);
                }
            }
        }
    } catch (Throwable $ignored) {
        // Leave PHP's configured timezone alone if the database is unreachable.
    }

    $done = true;
}

/**
 * Operational database: users, catalog, kiosk carts, transactions.
 */
function db_store(): PDO
{
    return db_connection('store');
}

/**
 * Audit / reporting database: stock movements, login events, archived totals.
 */
function db_logs(): PDO
{
    return db_connection('logs');
}

/**
 * Run a block of work inside a transaction on one connection.
 *
 * The callback receives the PDO handle. Any exception rolls the whole block
 * back and is re-thrown, so callers never see a half-written unit of work.
 *
 * Deliberately refuses to nest: the kiosk confirmation and the daily archive
 * are handled by stored procedures that own their own transaction, and mixing
 * a PHP beginTransaction() around them would break the atomicity contract
 * (AGENTS.md §5 rules 3 and 8).
 *
 * @template T
 * @param callable(PDO):T $work
 * @param string          $role 'store' or 'logs'
 * @return T
 */
function db_transaction(callable $work, string $role = 'store')
{
    $pdo = db_connection($role);

    if ($pdo->inTransaction()) {
        throw new LogicException('db_transaction() cannot be nested on the same connection.');
    }

    $pdo->beginTransaction();

    try {
        $result = $work($pdo);
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Drop every cached handle (used by the CLI test harness).
 */
function db_disconnect_all(): void
{
    $pool = &db_pool();
    $pool = [];
}

/**
 * Is this exception a duplicate-key / unique-constraint violation?
 */
function db_is_duplicate_key(Throwable $e): bool
{
    if (!$e instanceof PDOException) {
        return false;
    }

    return (string)$e->getCode() === '23000'
        || (isset($e->errorInfo[1]) && (int)$e->errorInfo[1] === 1062);
}

/**
 * Read a single scalar with a prepared statement.
 *
 * @param mixed $params
 * @return mixed
 */
function db_value(string $sql, array $params = [], string $role = 'store')
{
    $stmt = db_connection($role)->prepare($sql);
    $stmt->execute($params);
    $value = $stmt->fetchColumn();
    $stmt->closeCursor();

    return $value;
}

/**
 * Row counts for the objects the application expects, per database. Used by
 * the admin status page to prove the import order was followed.
 *
 * @return array<string, array<string,int>>
 */
function db_expected_objects(): array
{
    return [
        'store' => ['tables' => 9, 'views' => 5, 'triggers' => 4, 'routines' => 2],
        'logs'  => ['tables' => 3, 'views' => 0, 'triggers' => 0, 'routines' => 1],
    ];
}

/**
 * Diagnostic snapshot for the admin status page. Never exposes the password.
 *
 * @return array<string, mixed>
 */
function db_diagnostics(): array
{
    $settings = db_config();
    $expected = db_expected_objects();

    $report = [
        'host'           => $settings['host'] . ':' . $settings['port'],
        'user'           => $settings['user'],
        'server_version' => null,
        'server_id'      => null,
        'same_server'    => null,
        'databases'      => [],
        'error'          => null,
    ];

    try {
        $serverIds = [];

        foreach (['store' => db_store(), 'logs' => db_logs()] as $role => $pdo) {
            $name = $settings[$role];
            $started = microtime(true);

            $version = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
            $serverIds[$role] = (string)$pdo->query('SELECT @@server_id')->fetchColumn();

            $objects = ['tables' => 0, 'views' => 0];
            $engines = [];

            $stmt = $pdo->prepare(
                'SELECT TABLE_NAME, TABLE_TYPE, ENGINE
                   FROM information_schema.TABLES
                  WHERE TABLE_SCHEMA = ?'
            );
            $stmt->execute([$name]);
            foreach ($stmt->fetchAll() as $row) {
                if ($row['TABLE_TYPE'] === 'VIEW') {
                    $objects['views']++;
                    continue;
                }
                $objects['tables']++;
                $engine = (string)$row['ENGINE'];
                $engines[$engine] = ($engines[$engine] ?? 0) + 1;
            }

            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ?'
            );
            $stmt->execute([$name]);
            $objects['triggers'] = (int)$stmt->fetchColumn();

            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ?'
            );
            $stmt->execute([$name]);
            $objects['routines'] = (int)$stmt->fetchColumn();

            $missing = [];
            foreach ($expected[$role] as $kind => $count) {
                if (($objects[$kind] ?? 0) < $count) {
                    $missing[$kind] = $count - ($objects[$kind] ?? 0);
                }
            }

            $report['databases'][$role] = [
                'name'       => $name,
                'version'    => $version,
                'latency_ms' => round((microtime(true) - $started) * 1000, 1),
                'objects'    => $objects,
                'expected'   => $expected[$role],
                'missing'    => $missing,
                'engines'    => $engines,
                'all_innodb' => $engines !== [] && array_keys($engines) === ['InnoDB'],
            ];

            $report['server_version'] = $version;
        }

        $report['same_server'] = count(array_unique($serverIds)) === 1;
        $report['server_id']   = current($serverIds) ?: null;
    } catch (Throwable $e) {
        $report['error'] = $e->getMessage();
    }

    return $report;
}
