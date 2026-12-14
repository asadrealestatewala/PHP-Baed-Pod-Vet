<?php

// PHP 7.0 has no str_starts_with()/str_contains() (added in PHP 8).
if (!function_exists('str_starts_with')) {
    function str_starts_with($haystack, $needle)
    {
        return strncmp((string) $haystack, (string) $needle, strlen((string) $needle)) === 0;
    }
}
if (!function_exists('str_contains')) {
    function str_contains($haystack, $needle)
    {
        return $needle === '' || strpos((string) $haystack, (string) $needle) !== false;
    }
}

final class Db
{
    private static $pdo = null;
    private static $columns = array();

    public static function pdo()
    {
        if (self::$pdo === null) {
            $c = require dirname(__DIR__).'/config.php';
            date_default_timezone_set($c['timezone'] ?? 'UTC');
            $driver = isset($c['db_driver']) ? $c['db_driver'] : 'mysql';
            if ($driver === 'sqlite') {
                $path = $c['db_path'];
                $dir = dirname($path);
                if (!is_dir($dir)) {
                    mkdir($dir, 0755, true);
                }
                self::$pdo = new PDO('sqlite:'.$path, null, null, array(
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ));
                self::$pdo->exec('PRAGMA foreign_keys = ON');
            } else {
                $dsn = 'mysql:host='.$c['db_host'].';port='.(int)($c['db_port'] ?? 3306)
                    .';dbname='.$c['db_name'].';charset=utf8mb4';
                self::$pdo = new PDO($dsn, $c['db_user'], $c['db_pass'], array(
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ));
            }
        }
        return self::$pdo;
    }

    /** Business tables that belong to one clinic and get a clinic_id column. */
    const TENANT_TABLES = array(
        'clinic_settings', 'branches', 'clients', 'pets', 'employees', 'services', 'products',
        'vendors', 'vendor_settlements', 'vendor_purchases', 'vendor_purchase_items', 'coupons',
        'expense_categories', 'expenses', 'appointments', 'appointment_services',
        'appointment_products', 'billing', 'billing_items', 'soap_notes', 'vaccinations',
        'dewormings', 'prescriptions', 'prescription_medications', 'lab_test_results',
        'procedures', 'procedure_materials', 'body_weight_records', 'lab_reports', 'reminders',
        'forms', 'form_pages', 'cage_types', 'cage_units', 'boarding_settings', 'boarding_stays',
        'boarding_care_log', 'boarding_medications', 'notifications', 'client_accounts',
    );

    const SCHEMA_VERSION = 1;

    /**
     * One-time upgrade of an existing database:
     *  - adds clinic_id to every business table so clinics stop sharing data
     *    (rows that already exist stay with clinic 1, the original clinic);
     *  - links each clinic_settings row to its clinic;
     *  - adds the two columns the SQLite conversion had mangled
     *    (expenses.date, boarding_medications.interval_minutes).
     */
    public static function migrate()
    {
        static $done = false;
        if ($done) {
            return;
        }
        $pdo = self::pdo();
        $pdo->exec('CREATE TABLE IF NOT EXISTS pv_meta (meta_key VARCHAR(64) PRIMARY KEY, meta_value VARCHAR(255))');
        $row = self::one('SELECT meta_value FROM pv_meta WHERE meta_key = ?', array('schema_version'));
        if ($row !== null && (int) $row['meta_value'] >= self::SCHEMA_VERSION) {
            $done = true;
            return;
        }
        $existing = self::tableNames();
        if (!in_array('users', $existing, true)) {
            return; // Not installed yet; install.php runs this again afterwards.
        }
        foreach (self::TENANT_TABLES as $table) {
            if (!in_array($table, $existing, true) || in_array('clinic_id', self::columns($table), true)) {
                continue;
            }
            if ($table === 'clinic_settings') {
                $pdo->exec('ALTER TABLE `clinic_settings` ADD COLUMN clinic_id INTEGER');
                $pdo->exec('UPDATE `clinic_settings` SET clinic_id = id WHERE clinic_id IS NULL');
            } else {
                $pdo->exec('ALTER TABLE `'.$table.'` ADD COLUMN clinic_id INTEGER DEFAULT 1');
            }
            unset(self::$columns[$table]);
        }
        $extra = array(
            'expenses' => array('date', 'TEXT'),
            'boarding_medications' => array('interval_minutes', 'INTEGER'),
        );
        foreach ($extra as $table => $col) {
            if (in_array($table, $existing, true) && !in_array($col[0], self::columns($table), true)) {
                $pdo->exec('ALTER TABLE `'.$table.'` ADD COLUMN `'.$col[0].'` '.$col[1]);
                unset(self::$columns[$table]);
            }
        }
        if ($row === null) {
            self::run('INSERT INTO pv_meta (meta_key, meta_value) VALUES (?, ?)', array('schema_version', (string) self::SCHEMA_VERSION));
        } else {
            self::run('UPDATE pv_meta SET meta_value = ? WHERE meta_key = ?', array((string) self::SCHEMA_VERSION, 'schema_version'));
        }
        $done = true;
    }

    public static function tableNames()
    {
        if (self::isSqlite()) {
            return array_column(self::all("SELECT name FROM sqlite_master WHERE type = 'table'"), 'name');
        }
        return array_map('current', self::all('SHOW TABLES'));
    }

    public static function isSqlite()
    {
        $c = require dirname(__DIR__).'/config.php';
        return (isset($c['db_driver']) ? $c['db_driver'] : 'mysql') === 'sqlite';
    }

    public static function all($sql, array $params = array())
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public static function one($sql, array $params = array())
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public static function run($sql, array $params = array())
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    public static function columns($table)
    {
        if (!isset(self::$columns[$table])) {
            if (self::isSqlite()) {
                $rows = self::all('PRAGMA table_info(`'.$table.'`)');
                self::$columns[$table] = array_column($rows, 'name');
            } else {
                self::$columns[$table] = array_column(self::all('DESCRIBE `'.$table.'`'), 'Field');
            }
        }
        return self::$columns[$table];
    }

    /** Insert only the columns that actually exist in the table. */
    public static function insert($table, array $data)
    {
        $allowed = self::columns($table);
        $data = array_intersect_key($data, array_flip($allowed));
        if ($data === array()) {
            throw new RuntimeException('No valid columns for '.$table);
        }
        $cols = array_keys($data);
        $sql = 'INSERT INTO `'.$table.'` (`'.implode('`, `', $cols).'`) VALUES ('
            .implode(', ', array_map(function ($c) { return ':'.$c; }, $cols)).')';
        self::run($sql, self::keyParams($data));
        return (int) self::pdo()->lastInsertId();
    }

    public static function update($table, array $data, $where, array $params = array())
    {
        $allowed = self::columns($table);
        $data = array_intersect_key($data, array_flip($allowed));
        if ($data === array()) {
            return 0;
        }
        $sets = array();
        foreach (array_keys($data) as $c) {
            $sets[] = '`'.$c.'` = :set_'.$c;
        }
        $sql = 'UPDATE `'.$table.'` SET '.implode(', ', $sets).' WHERE '.$where;
        $merged = array();
        foreach ($data as $k => $v) {
            $merged['set_'.$k] = $v;
        }
        return self::run($sql, array_merge($merged, $params));
    }

    public static function delete($table, $where, array $params = array())
    {
        return self::run('DELETE FROM `'.$table.'` WHERE '.$where, $params);
    }

    private static function keyParams(array $data)
    {
        $out = array();
        foreach ($data as $k => $v) {
            $out[':'.$k] = $v;
        }
        return $out;
    }
}
