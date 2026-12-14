<?php

require __DIR__.'/inc/Db.php';

$config = require __DIR__.'/config.php';
$isSqlite = (isset($config['db_driver']) ? $config['db_driver'] : 'mysql') === 'sqlite';
header('Content-Type: text/html; charset=utf-8');

if (empty($config['install_enabled'])) {
    http_response_code(403);
    echo 'Installer disabled. Set install_enabled = true in config.php to run it.';
    exit;
}

$done = 0;
$adminPassword = null;
$errors = array();
if (isset($_POST['install'])) {
    $file = $isSqlite ? __DIR__.'/schema.sqlite' : __DIR__.'/schema.sql';
    $sql = (string) file_get_contents($file);
    if (!$isSqlite) {
        $sql = preg_replace('/^CREATE DATABASE[^;]*;/mi', '', $sql);
        $sql = preg_replace('/^USE\s+[^;]*;/mi', '', $sql);
    }
    // CREATE TABLE IF NOT EXISTS is idempotent, so a reinstall is safe.
    foreach (explode(';', $sql) as $statement) {
        $statement = trim($statement);
        if ($statement === '' || str_starts_with($statement, '--')) {
            continue;
        }
        try {
            Db::pdo()->exec($statement);
            $done++;
        } catch (Throwable $e) {
            if (!str_contains($e->getMessage(), 'UNIQUE constraint failed')
                && !str_contains($e->getMessage(), 'already exists')) {
                $errors[] = $e->getMessage();
            }
        }
    }
    try {
        if (!$isSqlite) {
            Db::pdo()->exec('CREATE TABLE IF NOT EXISTS auth_tokens (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                token VARCHAR(128) NOT NULL,
                refresh_token VARCHAR(128) DEFAULT NULL,
                expires_at DATETIME NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_auth_tokens_token (token)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            Db::run('INSERT IGNORE INTO clinics (id, clinic_name, slug) VALUES (1, ?, ?)', array('PodVet Clinic', 'podvet'));
            Db::run('INSERT IGNORE INTO clinic_settings (id, clinic_name, brand_color) VALUES (1, ?, ?)', array('PodVet Clinic', '#2563eb'));
        }
        Db::migrate();
        if (!Db::one('SELECT id FROM users WHERE username = ?', array('admin'))) {
            // No shared default password: use the one typed in, or generate one and show it once.
            $chosen = isset($_POST['admin_password']) ? (string) $_POST['admin_password'] : '';
            $adminPassword = strlen($chosen) >= 8 ? $chosen : bin2hex(random_bytes(6));
            Db::insert('users', array(
                'name' => 'Admin', 'username' => 'admin', 'email' => 'admin@podvet.local',
                'password' => password_hash($adminPassword, PASSWORD_DEFAULT),
                'role' => 'OWNER', 'clinic_id' => 1,
            ));
        }
        if (!Db::one('SELECT id FROM clinic_settings WHERE clinic_id = 1 ORDER BY id LIMIT 1')) {
            Db::insert('clinic_settings', array('clinic_id' => 1, 'clinic_name' => 'PodVet Clinic', 'brand_color' => '#2563eb'));
        }
    } catch (Throwable $e) {
        $errors[] = $e->getMessage();
    }
}
?>
<!doctype html>
<html><head><meta charset="utf-8"><title>PodVet install</title></head><body>
<h1>PodVet PHP install</h1>
<p>Storage: <strong><?= $isSqlite ? 'SQLite (no database server needed)' : 'MySQL' ?></strong></p>
<?php if (isset($_POST['install'])): ?>
    <p>Statements run: <?= $done ?></p>
    <?php if ($errors): ?><pre><?= htmlspecialchars(implode("\n", $errors)) ?></pre><?php endif; ?>
    <?php if ($adminPassword !== null): ?>
        <p><strong>Login:</strong> admin / <code><?= htmlspecialchars($adminPassword) ?></code></p>
        <p>Write this password down now. It is not shown again.</p>
    <?php else: ?>
        <p>The admin account already existed, so its password was not changed.</p>
    <?php endif; ?>
    <p style="color:#b00"><strong>IMPORTANT:</strong> Set <code>install_enabled</code> to false in config.php now.</p>
<?php else: ?>
    <form method="post">
        <p><label>Admin password (at least 8 characters, leave blank to generate one):<br>
        <input type="password" name="admin_password" minlength="8" autocomplete="new-password"></label></p>
        <button name="install" value="1">Create database tables and admin user</button>
    </form>
<?php endif; ?>
</body></html>
