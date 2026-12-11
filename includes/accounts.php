<?php
/**
 * PATADOCS — optional customer accounts.
 *
 * Buying never requires an account (M-Pesa + My Library on the device is enough). An account adds:
 *   • the same library on every phone / computer (sign in → all purchases and subscriptions are there);
 *   • subscription management (status, renewals, reminders, billing history);
 *   • sign-in by e-mail link (no password needed) or by e-mail / phone + password.
 *
 * Ownership is never taken from a phone number alone (anyone can type a number): an order joins an account when
 *   – it was bought while signed in, or
 *   – this browser holds the order's secret key (My Library cookie, receipt link, Recover purchase), or
 *   – it carries the account's e-mail address and that address was verified (sign-in link clicked).
 */

const PD_REMEMBER_COOKIE = 'pd_rm';

function accounts_enabled(): bool { return setting('accounts_enabled', '1') === '1'; }

/** The signed-in customer (row from users) or null. Restores a "remember me" login from its cookie. */
function user_current(bool $reload = false): ?array
{
    static $cache = false;
    if ($reload) { $cache = false; }
    if ($cache !== false) { return $cache; }
    $cache = null;
    if (!accounts_enabled() || session_status() !== PHP_SESSION_ACTIVE) { return null; }
    $id = (int)($_SESSION['user_id'] ?? 0);
    if (!$id && !empty($_COOKIE[PD_REMEMBER_COOKIE])) {
        $t = user_token_use((string)$_COOKIE[PD_REMEMBER_COOKIE], 'remember', false);
        if ($t) { $id = (int)$t['user_id']; session_regenerate_id(true); $_SESSION['user_id'] = $id; $_SESSION['user_since'] = time() + 1; }
        else { user_cookie_set(PD_REMEMBER_COOKIE, '', -3600); }
    }
    if ($id) {
        $u = db_row("SELECT * FROM users WHERE id = ? AND status = 'active'", [$id]);
        // "Sign out on all devices" / a password change ends every session that started before it
        if ($u && $u['signout_at'] && (int)($_SESSION['user_since'] ?? 0) <= strtotime((string)$u['signout_at'])) { $u = null; }
        if ($u) { $cache = $u; } else { unset($_SESSION['user_id'], $_SESSION['user_since']); }
    }
    return $cache;
}

function user_id(): int { $u = user_current(); return $u ? (int)$u['id'] : 0; }

function user_cookie_set(string $name, string $val, int $ttl): void
{
    if ($ttl < 0) { unset($_COOKIE[$name]); } else { $_COOKIE[$name] = $val; }
    if (!headers_sent()) { setcookie($name, $val, ['expires' => time() + $ttl, 'path' => (site_root_path() ?: '/'), 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Lax']); }
}

function user_display(array $u): string
{
    return (string)($u['name'] ?: ($u['email'] ?: ($u['phone'] ? '0' . substr((string)$u['phone'], 3) : 'Account')));
}

// ============================================================================
// TOKENS (remember-me, e-mail sign-in links) — selector + hashed validator
// ============================================================================

/** Creates a token and returns "selector.validator" (the only place the validator exists in clear). */
function user_token_create(int $userId, string $type, int $seconds): string
{
    $sel = bin2hex(random_bytes(8)); $val = bin2hex(random_bytes(24));
    db_exec('INSERT INTO user_tokens (user_id, type, selector, token_hash, expires_at, ip) VALUES (?, ?, ?, ?, (NOW() + INTERVAL ? SECOND), ?)',
        [$userId, $type, $sel, hash('sha256', $val), $seconds, client_ip()]);
    return $sel . '.' . $val;
}

/** Validates "selector.validator"; one-time tokens are consumed. Returns the token row or null. */
function user_token_use(string $raw, string $type, bool $consume = true): ?array
{
    if (!preg_match('/^([a-f0-9]{16})\.([a-f0-9]{48})$/', $raw, $m)) { return null; }
    $t = db_row('SELECT * FROM user_tokens WHERE selector = ? AND type = ? AND used_at IS NULL AND expires_at > NOW()', [$m[1], $type]);
    if (!$t || !hash_equals((string)$t['token_hash'], hash('sha256', $m[2]))) { return null; }
    if ($consume) { db_exec('UPDATE user_tokens SET used_at = NOW() WHERE id = ?', [$t['id']]); }
    return $t;
}

// ============================================================================
// SIGN UP / SIGN IN / SIGN OUT
// ============================================================================

function user_find(string $ident): ?array
{
    $ident = trim($ident);
    if ($ident === '') { return null; }
    if (strpos($ident, '@') !== false) { return db_row('SELECT * FROM users WHERE email = ?', [mb_strtolower($ident)]); }
    $p = normalize_phone($ident);
    return $p !== '' ? db_row('SELECT * FROM users WHERE phone = ?', [$p]) : null;
}

/** Registers a customer. Returns ['ok', 'message', 'user']. */
function user_register(string $name, string $email, string $phone, string $password): array
{
    $email = mb_strtolower(trim($email)); $rawPhone = trim($phone); $phone = $rawPhone !== '' ? normalize_phone($rawPhone) : '';
    if ($email === '' && $rawPhone === '') { return ['ok' => false, 'message' => 'Enter your e-mail address or phone number.']; }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { return ['ok' => false, 'message' => 'That e-mail address does not look right.']; }
    if ($rawPhone !== '' && $phone === '') { return ['ok' => false, 'message' => 'Enter a valid Kenyan phone number, e.g. 0712 345 678.']; }
    if (strlen($password) < 8) { return ['ok' => false, 'message' => 'Choose a password of at least 8 characters.']; }
    if ($email !== '' && db_val('SELECT id FROM users WHERE email = ?', [$email])) { return ['ok' => false, 'message' => 'An account with this e-mail already exists. Sign in, or use “E-mail me a sign-in link”.']; }
    if ($phone !== '' && db_val('SELECT id FROM users WHERE phone = ?', [$phone])) { return ['ok' => false, 'message' => 'An account with this phone number already exists. Please sign in.']; }
    $id = db_insert('INSERT INTO users (name, email, phone, password_hash, created_ip) VALUES (?, ?, ?, ?, ?)',
        [mb_substr(trim($name), 0, 120) ?: null, $email ?: null, $phone ?: null, password_hash($password, PASSWORD_DEFAULT), client_ip()]);
    return ['ok' => true, 'message' => '', 'user' => db_row('SELECT * FROM users WHERE id = ?', [$id])];
}

/** Password sign-in with brute-force protection. Returns ['ok', 'message', 'user']. */
function user_password_login(string $ident, string $password): array
{
    $fail = ['ok' => false, 'message' => 'Wrong e-mail / phone or password. Forgot it? Use “E-mail me a sign-in link”.'];
    if (!rate_limit('ulogin:ip:' . client_ip(), 15, 900) || !rate_limit('ulogin:id:' . mb_strtolower(trim($ident)), 8, 900)) {
        return ['ok' => false, 'message' => 'Too many attempts. Please wait 15 minutes, or use “E-mail me a sign-in link”.'];
    }
    $u = user_find($ident);
    if (!$u || !$u['password_hash'] || !password_verify($password, (string)$u['password_hash'])) { return $fail; }
    if ($u['status'] !== 'active') { return ['ok' => false, 'message' => 'This account is suspended. Please contact us.']; }
    if (password_needs_rehash((string)$u['password_hash'], PASSWORD_DEFAULT)) { db_exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $u['id']]); }
    return ['ok' => true, 'message' => '', 'user' => $u];
}

/** Starts the session for a user, optionally remembers the browser, and joins this device's purchases to the account. */
function user_login_start(array $u, bool $remember = true): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) { session_boot(); }
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$u['id'];
    $_SESSION['user_since'] = time();
    db_exec('UPDATE users SET last_login_at = NOW(), last_login_ip = ? WHERE id = ?', [client_ip(), $u['id']]);
    if ($remember) { user_cookie_set(PD_REMEMBER_COOKIE, user_token_create((int)$u['id'], 'remember', 86400 * 180), 86400 * 180); }
    $u = user_current(true);
    if ($u) { user_claim_orders($u); }
}

function user_logout(bool $everywhere = false): void
{
    $u = user_current();
    if (!empty($_COOKIE[PD_REMEMBER_COOKIE]) && preg_match('/^([a-f0-9]{16})\./', (string)$_COOKIE[PD_REMEMBER_COOKIE], $m)) { db_exec('DELETE FROM user_tokens WHERE selector = ?', [$m[1]]); }
    if ($u && $everywhere) { user_end_other_sessions((int)$u['id']); }
    user_cookie_set(PD_REMEMBER_COOKIE, '', -3600);
    unset($_SESSION['user_id'], $_SESSION['user_since']);
    if (session_status() === PHP_SESSION_ACTIVE) { session_regenerate_id(true); }
    user_current(true);
    library_orders(true);
}

/** Ends every session and remembered login of an account (the current one too, unless it signs in again). */
function user_end_other_sessions(int $userId): void
{
    db_exec("DELETE FROM user_tokens WHERE user_id = ? AND type = 'remember'", [$userId]);
    db_exec('UPDATE users SET signout_at = NOW() WHERE id = ?', [$userId]);
}

/**
 * Sends a one-time sign-in link (30 minutes). Creates the account when the address is new — signing in by e-mail IS
 * registering. Always answers the same way so it cannot be used to find out who has an account.
 */
function user_send_login_link(string $email, string $next = ''): array
{
    $email = mb_strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { return ['ok' => false, 'message' => 'Enter a valid e-mail address.']; }
    if (!rate_limit('ulink:ip:' . client_ip(), 8, 3600) || !rate_limit('ulink:em:' . $email, 4, 3600)) { return ['ok' => false, 'message' => 'Too many sign-in links requested. Please check your inbox (and spam folder) or try again in an hour.']; }
    $u = db_row('SELECT * FROM users WHERE email = ?', [$email]);
    if (!$u) { $id = db_insert('INSERT INTO users (email, created_ip) VALUES (?, ?)', [$email, client_ip()]); $u = db_row('SELECT * FROM users WHERE id = ?', [$id]); }
    if ($u['status'] === 'active') {
        $tok = user_token_create((int)$u['id'], 'login', 1800);
        $link = page_url('account', 'login=' . rawurlencode($tok) . ($next !== '' ? '&next=' . rawurlencode($next) : ''));
        $site = setting('site_name', 'PATADOCS');
        send_mail($email, 'Your ' . $site . ' sign-in link', implode("\n", [
            'Hello' . ($u['name'] ? ' ' . $u['name'] : '') . ',', '',
            'Tap this link to sign in to ' . $site . ' (valid for 30 minutes, works once):', $link, '',
            'Signed in, you see all your purchased documents and your subscription on any device.', '',
            'Did not ask for this? Ignore this e-mail — nothing happens.', '', $site]));
    }
    return ['ok' => true, 'message' => 'Check your e-mail: we sent a sign-in link to ' . $email . '. It works for 30 minutes. (Look in Spam / Promotions if you do not see it.)'];
}

/** Consumes a sign-in link. Marks the e-mail verified. Returns the user or null. */
function user_login_with_link(string $raw): ?array
{
    $t = user_token_use($raw, 'login');
    if (!$t) { return null; }
    $u = db_row("SELECT * FROM users WHERE id = ? AND status = 'active'", [$t['user_id']]);
    if (!$u) { return null; }
    db_exec('UPDATE users SET email_verified = 1 WHERE id = ?', [$u['id']]);
    $u['email_verified'] = 1;
    user_login_start($u, true);
    return $u;
}

// ============================================================================
// ORDERS ↔ ACCOUNT
// ============================================================================

/**
 * Joins to the account: every order this browser holds the key for (My Library), and — when the e-mail is verified —
 * paid orders placed with that e-mail. Never takes an order that already belongs to someone else.
 */
function user_claim_orders(array $u): int
{
    $n = 0;
    foreach (library_device_orders() as $o) {
        if (empty($o['user_id'])) { $n += db_exec('UPDATE orders SET user_id = ? WHERE id = ? AND user_id IS NULL', [$u['id'], $o['id']]); }
    }
    if (!empty($u['email']) && (int)$u['email_verified'] === 1) {
        $n += db_exec("UPDATE orders SET user_id = ? WHERE user_id IS NULL AND email = ? AND status = 'paid'", [$u['id'], $u['email']]);
    }
    if ($n) { library_orders(true); }
    return $n;
}

/** Adds one order (whose key was just proven) to the signed-in account. */
function user_attach_order(array $o): void
{
    $uid = user_id();
    if ($uid && empty($o['user_id'])) { db_exec('UPDATE orders SET user_id = ? WHERE id = ? AND user_id IS NULL', [$uid, $o['id']]); library_orders(true); }
}

/** Orders of an account, newest first. */
function user_orders(int $userId): array
{
    return db_all('SELECT * FROM orders WHERE user_id = ? ORDER BY id DESC LIMIT 500', [$userId]);
}

/** Who to e-mail about an order: the order's address, else its account's. */
function order_contact_email(array $o): string
{
    if (!empty($o['email'])) { return (string)$o['email']; }
    if (!empty($o['user_id'])) { return (string)db_val('SELECT email FROM users WHERE id = ?', [$o['user_id']]); }
    return '';
}

/** A same-site path to return to after signing in (never another site, never the admin area). */
function user_safe_next(string $next): string
{
    if ($next === '' || $next[0] !== '/' || strpos($next, '//') === 0 || strpos($next, '\\') !== false || stripos($next, '/admin') !== false || preg_match('/[\r\n]/', $next)) { return ''; }
    return $next;
}
