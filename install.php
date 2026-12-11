<?php
/**
 * PATADOCS — web installer. Open https://YOUR-DOMAIN/install.php once:
 * checks the server, imports database.sql, writes includes/config.php, creates the Super Admin, then deletes itself.
 * It refuses to run when includes/config.php already exists (an installed site can never be reset from the web).
 */
declare(strict_types=1);
error_reporting(E_ALL); ini_set('display_errors', '0');
header('X-Robots-Tag: noindex, nofollow'); header('X-Frame-Options: DENY'); header('Referrer-Policy: no-referrer');
$root = __DIR__; $cfg = $root . '/includes/config.php';
session_name('pd_install'); session_start();
if (empty($_SESSION['t'])) { $_SESSION['t'] = bin2hex(random_bytes(16)); }
$h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };

if (is_file($cfg)) {
    http_response_code(403);
    echo '<!DOCTYPE html><meta charset="utf-8"><title>Already installed</title><body style="font-family:Tahoma,sans-serif;padding:40px;text-align:center"><h1>PATADOCS is already installed</h1><p>For your security this installer will not run again. Delete <code>install.php</code> from the server.</p><p><a href="./">Open the site</a> · <a href="admin/">Admin</a></p>';
    exit;
}

// ---- Requirements ----
$checks = [
    ['PHP 7.4 or newer', version_compare(PHP_VERSION, '7.4.0', '>='), PHP_VERSION, true],
    ['pdo_mysql', extension_loaded('pdo_mysql'), '', true], ['mbstring', extension_loaded('mbstring'), '', true],
    ['fileinfo', extension_loaded('fileinfo'), '', true], ['gd (previews)', extension_loaded('gd'), '', true], ['json', function_exists('json_encode'), '', true],
    ['curl (Payment Hub)', extension_loaded('curl'), 'needed to take M-Pesa payments', false], ['zip (Word previews / text)', class_exists('ZipArchive'), '', false],
    ['includes/ writable (to write config.php)', is_writable($root . '/includes'), '', true],
    ['uploads/ writable', is_writable($root . '/uploads'), '', true],
];
$fn = function_exists('shell_exec') && !in_array('shell_exec', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true);
$checks[] = ['pdftoppm / pdftotext (better previews, full-text search)', $fn && trim((string)@shell_exec('command -v pdftoppm 2>/dev/null')) !== '', 'optional — PATADOCS falls back automatically', false];
$blocking = array_filter($checks, function ($c) { return $c[3] && !$c[1]; });

$err = ''; $done = null;
$in = function ($k, $d = '') { return trim((string)($_POST[$k] ?? $d)); };
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$blocking) {
    try {
        if (!hash_equals($_SESSION['t'], (string)($_POST['t'] ?? ''))) { throw new RuntimeException('The form expired. Reload the page and try again.'); }
        $user = $in('admin_user'); $email = $in('admin_email'); $pass = (string)($_POST['admin_pass'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_.-]{3,40}$/', $user)) { throw new RuntimeException('Admin username: 3–40 letters, numbers, dots, dashes or underscores.'); }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { throw new RuntimeException('Enter a valid admin email address.'); }
        if (strlen($pass) < 10 || !preg_match('/[A-Za-z]/', $pass) || !preg_match('/\d/', $pass)) { throw new RuntimeException('Admin password: at least 10 characters with letters and numbers.'); }
        $base = rtrim($in('base_url'), '/');
        if ($base !== '' && !preg_match('#^https?://[A-Za-z0-9.\-]+(:\d+)?(/[A-Za-z0-9._\-/]*)?$#', $base)) { throw new RuntimeException('Site address must look like https://example.co.ke (or leave it empty).'); }
        $priv = rtrim($in('private_dir'), '/\\');
        if ($priv !== '') {
            if (!is_dir($priv) && !@mkdir($priv, 0775, true)) { throw new RuntimeException('Could not create the private documents folder ' . $priv . '. Create it in the file manager first.'); }
            if (!is_writable($priv)) { throw new RuntimeException('The private documents folder is not writable by PHP.'); }
        }
        $dbHost = $in('db_host', 'localhost'); $dbName = $in('db_name'); $dbUser = $in('db_user'); $dbPass = (string)($_POST['db_pass'] ?? '');
        $pdo = new PDO('mysql:host=' . $dbHost . ';dbname=' . $dbName . ';charset=utf8mb4', $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
        // Import the schema: every statement in database.sql ends with ";" at the end of a line
        $sql = (string)file_get_contents($root . '/database.sql');
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        foreach (preg_split('/;\s*$/m', $sql) as $stmt) { if (trim($stmt) !== '') { $pdo->exec($stmt); } }
        $st = $pdo->prepare("INSERT INTO admin_users (username, email, full_name, password_hash, role) VALUES (?, ?, ?, ?, 'SUPER_ADMIN')");
        $st->execute([$user, $email, $in('admin_name') ?: $user, password_hash($pass, PASSWORD_DEFAULT)]);
        $site = $in('site_name') ?: 'PATADOCS';
        $set = $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        foreach (['site_name' => $site, 'site_email' => $email, 'cron_key' => bin2hex(random_bytes(16))] as $k => $v) { $set->execute([$k, $v]); }
        $q = function ($v) { return var_export((string)$v, true); };
        $conf = "<?php\n/** PATADOCS configuration — written by install.php on " . date('Y-m-d H:i') . ". Everything else is in Admin → Settings. */\n"
            . "define('DB_HOST', " . $q($dbHost) . ");\ndefine('DB_NAME', " . $q($dbName) . ");\ndefine('DB_USER', " . $q($dbUser) . ");\ndefine('DB_PASS', " . $q($dbPass) . ");\n\n"
            . "define('APP_ENV', 'production');\ndefine('BASE_URL', " . $q($base) . ");\ndefine('APP_SECRET', " . $q(bin2hex(random_bytes(32))) . ");\n"
            . "define('APP_TIMEZONE', 'Africa/Nairobi');\ndefine('TRUST_PROXY', " . (!empty($_POST['proxy']) ? 'true' : 'false') . ");\n\n"
            . "define('PRIVATE_DIR', " . ($priv !== '' ? $q($priv) : "dirname(__DIR__) . '/private_documents'") . ");\ndefine('UPLOAD_DIR', dirname(__DIR__) . '/uploads');\n";
        if (@file_put_contents($cfg, $conf, LOCK_EX) === false) { throw new RuntimeException('Could not write includes/config.php — make the includes/ folder writable and try again.'); }
        @chmod($cfg, 0640);
        foreach (['uploads/previews', 'uploads/temporary', 'private_documents'] as $d) { if (!is_dir($root . '/' . $d)) { @mkdir($root . '/' . $d, 0775, true); } }
        $_SESSION = [];
        $done = ['deleted' => @unlink(__FILE__), 'base' => $base];
    } catch (PDOException $e) {
        $err = 'Database error: ' . $e->getMessage() . ' — check the database name, user and password (the user needs ALL PRIVILEGES on the database).';
    } catch (Throwable $e) { $err = $e->getMessage(); }
}
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Install PATADOCS</title>
<style>
body{font-family:Tahoma,Verdana,sans-serif;background:#c0c0c0;margin:0;padding:24px 12px;color:#000}
.box{max-width:760px;margin:auto;background:#d8d8d8;border:2px solid #808080;border-radius:4px}
.hd{background:linear-gradient(90deg,#000080,#2e86c1);color:#fff;padding:14px 18px;font-weight:bold;font-size:1.3rem}
.bd{padding:18px}h2{color:#000080;font-size:1.05rem;margin:18px 0 8px}
label{display:block;font-weight:bold;margin:10px 0 4px}input[type=text],input[type=password],input[type=email]{width:100%;box-sizing:border-box;padding:9px;border:2px inset #808080;font-family:'Courier New',monospace;font-size:1rem}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:0 14px}@media(max-width:600px){.grid{grid-template-columns:1fr}}
.help{font-size:.85rem;color:#333;margin-top:3px}.ok{color:#005a00}.no{color:#a00000}
table{width:100%;border-collapse:collapse;font-size:.92rem}td{padding:5px 6px;border-bottom:1px solid #b0b0b0}
.err{background:#fde0e0;border:2px solid #c00;padding:10px;margin-bottom:12px}.succ{background:#eaffea;border:2px solid #005a00;padding:12px}
button{margin-top:18px;padding:12px 22px;font-weight:bold;font-size:1.05rem;background:#000080;color:#fff;border:2px outset #4040c0;cursor:pointer}
</style></head><body><div class="box"><div class="hd">PATADOCS — INSTALLATION</div><div class="bd">
<?php if ($done) { ?>
    <div class="succ"><strong>✅ PATADOCS is installed.</strong>
        <p><?= $done['deleted'] ? 'The installer deleted itself.' : '<strong class="no">Delete install.php from the server now</strong> (it could not delete itself).' ?></p>
        <p>Next: sign in at <a href="admin/">/admin/</a> → <strong>Settings → Payment Hub</strong> (M-Pesa), <strong>Settings → General</strong> (logo, contacts), then upload your first documents.
        Add a server cron every 5 minutes: <code>php <?= $h($root) ?>/cron.php</code> (Admin → Automation shows a URL version too).</p>
        <p><a href="./">Open the site</a></p></div>
<?php } else { ?>
    <?php if ($err) { echo '<div class="err">' . $h($err) . '</div>'; } ?>
    <h2>1. Server check</h2>
    <table><?php foreach ($checks as $c) { echo '<tr><td>' . $h($c[0]) . '</td><td class="' . ($c[1] ? 'ok">✔ OK' : ($c[3] ? 'no">✘ REQUIRED' : 'no">– missing')) . '</td><td class="help">' . $h($c[2]) . '</td></tr>'; } ?></table>
    <?php if ($blocking) { echo '<div class="err" style="margin-top:12px">Fix the REQUIRED items above (ask your host), then reload this page.</div>'; } else { ?>
    <form method="post" autocomplete="off"><input type="hidden" name="t" value="<?= $h($_SESSION['t']) ?>">
        <h2>2. Database</h2><p class="help">Create an empty MySQL / MariaDB database and a user with ALL PRIVILEGES on it (cPanel → MySQL Databases).</p>
        <div class="grid">
            <div><label>Database host</label><input type="text" name="db_host" value="<?= $h($in('db_host', 'localhost')) ?>" required></div>
            <div><label>Database name</label><input type="text" name="db_name" value="<?= $h($in('db_name')) ?>" required></div>
            <div><label>Database user</label><input type="text" name="db_user" value="<?= $h($in('db_user')) ?>" required></div>
            <div><label>Database password</label><input type="password" name="db_pass" value=""></div>
        </div>
        <h2>3. Site</h2>
        <div class="grid">
            <div><label>Site name</label><input type="text" name="site_name" value="<?= $h($in('site_name', 'PATADOCS')) ?>"></div>
            <div><label>Site address (optional)</label><input type="text" name="base_url" value="<?= $h($in('base_url')) ?>" placeholder="https://patadocs.co.ke"><div class="help">Empty = detected automatically. Set it once HTTPS works.</div></div>
        </div>
        <label>Private documents folder (recommended: outside public_html)</label><input type="text" name="private_dir" value="<?= $h($in('private_dir')) ?>" placeholder="<?= $h(dirname($root) . '/patadocs_private') ?>">
        <div class="help">Where original files are stored. Empty = <code>private_documents/</code> inside the site (protected by .htaccess).</div>
        <label style="font-weight:normal"><input type="checkbox" name="proxy" value="1"<?= !empty($_POST['proxy']) ? ' checked' : '' ?>> The site is behind Cloudflare or another proxy</label>
        <h2>4. Super Admin</h2>
        <div class="grid">
            <div><label>Username</label><input type="text" name="admin_user" value="<?= $h($in('admin_user', 'admin')) ?>" required></div>
            <div><label>Full name</label><input type="text" name="admin_name" value="<?= $h($in('admin_name')) ?>"></div>
            <div><label>Email</label><input type="email" name="admin_email" value="<?= $h($in('admin_email')) ?>" required></div>
            <div><label>Password (10+ characters, letters and numbers)</label><input type="password" name="admin_pass" required minlength="10"></div>
        </div>
        <button type="submit">INSTALL PATADOCS</button>
    </form>
    <?php } ?>
<?php } ?>
</div></div></body></html>
