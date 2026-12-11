<?php
/**
 * PATADOCS — "My Library": what a buyer owns, and reliable delivery of it.
 *
 * Why this exists: single-use download links (3 uses, 48 hours) failed real buyers. Android's download manager fetches
 * a file twice, e-mail scanners and WhatsApp previews "open" links, in-app browsers (Facebook, WhatsApp, TikTok,
 * Instagram) cannot save files at all, and a dropped mobile connection used up an attempt. People paid and still
 * could not get their document.
 *
 * Now a PAID ORDER IS AN ENTITLEMENT, not a link:
 *   • access is checked on every request with the order code + its secret key (known only to the buyer's browser,
 *     their receipt e-mail and "Recover purchase") — it never runs out after N clicks;
 *   • purchases last for ever (or Settings → Sales & access → "Access period"), passes for their number of days;
 *   • a fair-use cap per day (deliveries and distinct networks) stops a leaked link being shared at scale;
 *   • files are served with HTTP Range support (resumable downloads), repeats within 2 minutes are not counted,
 *     and HEAD requests (link checkers, download managers) are never counted;
 *   • every order this browser created or recovered is remembered in a long-lived HttpOnly cookie, so /library shows
 *     all purchases on this device without an account;
 *   • "Read online" opens the document in the built-in reader, which works even where downloads are blocked.
 */

require_once __DIR__ . '/payment_hub.php';

const PD_LIB_COOKIE = 'pd_lib';
const PD_LIB_MAX = 40;

// ============================================================================
// DEVICE LIBRARY (cookie)
// ============================================================================

/** [[order_code, access_key], ...] remembered on this device, newest first. */
function library_entries(): array
{
    $raw = (string)($_COOKIE[PD_LIB_COOKIE] ?? '');
    $out = [];
    foreach (explode(',', $raw) as $pair) {
        if (preg_match('/^(DOC-[A-Z0-9]{8})\.([a-f0-9]{32})$/', trim($pair), $m)) { $out[$m[1]] = [$m[1], $m[2]]; }
    }
    return array_values($out);
}

/** Remembers an order on this device (2-year HttpOnly cookie). Safe to call many times. */
function library_add(array $order): void
{
    if (empty($order['order_code']) || empty($order['access_key'])) { return; }
    $list = array_filter(library_entries(), function ($e) use ($order) { return $e[0] !== $order['order_code']; });
    array_unshift($list, [$order['order_code'], $order['access_key']]);
    $list = array_slice($list, 0, PD_LIB_MAX);
    $val = implode(',', array_map(function ($e) { return $e[0] . '.' . $e[1]; }, $list));
    $_COOKIE[PD_LIB_COOKIE] = $val;
    if (!headers_sent()) {
        setcookie(PD_LIB_COOKIE, $val, ['expires' => time() + 63072000, 'path' => (site_root_path() ?: '/'), 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Lax']);
    }
    user_attach_order($order);                                   // signed in → the purchase follows the account to every device
    library_orders(true);
}

/** Forgets one order on this device ("Remove from this device"). */
function library_remove(string $code): void
{
    $list = array_values(array_filter(library_entries(), function ($e) use ($code) { return $e[0] !== $code; }));
    $val = implode(',', array_map(function ($e) { return $e[0] . '.' . $e[1]; }, $list));
    $_COOKIE[PD_LIB_COOKIE] = $val;
    if (!headers_sent()) { setcookie(PD_LIB_COOKIE, $val, ['expires' => $val === '' ? time() - 3600 : time() + 63072000, 'path' => (site_root_path() ?: '/'), 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Lax']); }
}

/** The orders remembered on this device whose key still matches (newest first). */
function library_device_orders(): array
{
    $entries = library_entries();
    if (!$entries) { return []; }
    $codes = array_column($entries, 0); $keys = array_column($entries, 1, 0);
    $rows = db_all('SELECT * FROM orders WHERE order_code IN (' . implode(',', array_fill(0, count($codes), '?')) . ') ORDER BY id DESC', $codes);
    return array_values(array_filter($rows, function ($o) use ($keys) { return isset($keys[$o['order_code']]) && hash_equals((string)$o['access_key'], $keys[$o['order_code']]); }));
}

/** Everything this visitor owns: this device's orders plus, when signed in, every order of the account (newest first). */
function library_orders(bool $reset = false): array
{
    static $cache = null;
    if ($reset) { $cache = null; return []; }
    if ($cache !== null) { return $cache; }
    $all = [];
    foreach (library_device_orders() as $o) { $all[(int)$o['id']] = $o; }
    $uid = function_exists('user_id') ? user_id() : 0;
    if ($uid) { foreach (user_orders($uid) as $o) { $all[(int)$o['id']] = $o; } }
    krsort($all);
    return $cache = array_values($all);
}

// ============================================================================
// ENTITLEMENTS
// ============================================================================

function order_is_pass(array $o): bool { return (int)($o['pass_days'] ?? 0) > 0; }

/** A paid order whose access period has not ended. */
function order_access_active(array $o): bool
{
    if (($o['status'] ?? '') !== 'paid') { return false; }
    return empty($o['access_until']) || strtotime((string)$o['access_until']) > time();
}

/**
 * When access for a newly paid order ends (NULL = never). A subscription renewed before it ended continues from the
 * old end date (no paid day is lost), whether the buyer renewed early or late.
 */
function order_access_until_sql(array $o): ?string
{
    if (order_is_pass($o)) {
        $base = time();
        if (!empty($o['renews_order_id'])) {
            $prev = db_val("SELECT access_until FROM orders WHERE id = ? AND status = 'paid'", [$o['renews_order_id']]);
            if ($prev && strtotime((string)$prev) > $base) { $base = strtotime((string)$prev); }
        }
        return date('Y-m-d H:i:s', $base + 86400 * (int)$o['pass_days']);
    }
    $days = (int)setting('purchase_access_days', 0);
    return $days > 0 ? date('Y-m-d H:i:s', time() + 86400 * $days) : null;
}

/** Does this (paid) order cover this document? Purchases: the document or a bundle containing it. Passes: any paid, published document. */
function order_covers_doc(array $o, array $doc): bool
{
    if (order_is_pass($o)) { return $doc['status'] === 'published' && (int)$doc['is_free'] !== 1 && (float)$doc['price'] > 0; }   // a pass covers every paid document
    if ((int)$o['document_id'] === (int)$doc['id']) { return true; }
    if ($o['collection_id']) { return (bool)db_val('SELECT 1 FROM collection_documents WHERE collection_id = ? AND document_id = ?', [$o['collection_id'], $doc['id']]); }
    return false;
}

/** The order on this device that gives access to a document (an owned purchase first, then an active pass), or null. */
function library_access_for(array $doc): ?array
{
    $pass = null;
    foreach (library_orders() as $o) {
        if (!order_access_active($o)) { continue; }
        if (!order_is_pass($o) && order_covers_doc($o, $doc)) { return $o; }
        if (!$pass && order_is_pass($o) && order_covers_doc($o, $doc)) { $pass = $o; }
    }
    return $pass;
}

/** The active pass on this device (latest ending), or null. */
function library_active_pass(): ?array
{
    $best = null;
    foreach (library_orders() as $o) {
        if (order_is_pass($o) && order_access_active($o) && (!$best || strtotime((string)$o['access_until']) > strtotime((string)$best['access_until']))) { $best = $o; }
    }
    return $best;
}

/** Links for one document under an order: download (attachment), read (built-in reader), file (inline, used by the reader). */
function access_url(array $o, int $docId, string $mode = 'download'): string
{
    $q = 'o=' . rawurlencode((string)$o['order_code']) . '&k=' . rawurlencode((string)$o['access_key']) . '&d=' . $docId;
    if ($mode === 'read') { return url('reader.php?' . $q); }
    return url('download.php?' . $q . ($mode === 'file' ? '&inline=1' : ''));
}

/** Page that lists an order's documents with Download / Read buttons (what receipts and support link to). */
function order_page_url(array $o): string { return url('payment-success.php?' . order_qs($o)); }

/**
 * Checks a request for a document under an order (order code + key + document id).
 * Returns ['ok' => true, 'order', 'doc'] or ['ok' => false, 'reason' => invalid|unpaid|ended|not_covered|unavailable|refunded].
 */
function access_check(string $code, string $key, int $docId): array
{
    $o = order_by_code(strtoupper($code));
    if (!$o || !order_key_ok($o, $key)) { return ['ok' => false, 'reason' => 'invalid']; }
    if ($o['status'] === 'refunded') { return ['ok' => false, 'reason' => 'refunded']; }
    if ($o['status'] !== 'paid') {
        $o = order_refresh($o);                                // a late payment: ask the Hub before saying no
        if ($o['status'] !== 'paid') { return ['ok' => false, 'reason' => 'unpaid', 'order' => $o]; }
    }
    if (!order_access_active($o)) { return ['ok' => false, 'reason' => 'ended', 'order' => $o]; }
    $doc = doc_get($docId);
    if (!$doc || !order_covers_doc($o, $doc)) { return ['ok' => false, 'reason' => 'not_covered', 'order' => $o]; }
    if (empty($doc['file_name']) || !is_file(doc_private_path($doc))) {
        log_error('Paid file missing on disk: document ' . $docId . ' (' . $doc['file_name'] . ') for order ' . $o['order_code']);
        return ['ok' => false, 'reason' => 'unavailable', 'order' => $o];
    }
    return ['ok' => true, 'order' => $o, 'doc' => $doc];
}

/**
 * Fair use for an order: at most N counted deliveries a day and M different networks a day (stops a leaked link
 * becoming a public download). Passes are also limited to K different documents a day.
 * Returns '' when allowed, otherwise the reason shown to the visitor.
 */
function access_fair_use(array $o, int $docId): string
{
    $perDay = max(5, (int)setting('access_daily_limit', 30));
    $n = (int)db_val('SELECT COUNT(*) FROM download_logs WHERE order_id = ? AND created_at > (NOW() - INTERVAL 1 DAY)', [$o['id']]);
    if ($n >= $perDay) { return 'This purchase was opened ' . $n . ' times in the last 24 hours, the daily fair-use limit. Please try again tomorrow, or contact us if you need help.'; }
    $ip = client_ip();
    $ips = db_all('SELECT DISTINCT ip FROM download_logs WHERE order_id = ? AND created_at > (NOW() - INTERVAL 1 DAY)', [$o['id']]);
    $ipList = array_column($ips, 'ip');
    if (!in_array($ip, $ipList, true) && count($ipList) >= max(2, (int)setting('access_max_networks', 6))) {
        return 'This purchase is being opened from too many different networks today. For your security, please try again tomorrow or contact us.';
    }
    if (order_is_pass($o)) {
        $docs = array_map('intval', array_column(db_all('SELECT DISTINCT document_id FROM download_logs WHERE order_id = ? AND created_at > (NOW() - INTERVAL 1 DAY)', [$o['id']]), 'document_id'));
        if (!in_array($docId, $docs, true) && count($docs) >= order_docs_per_day($o)) {
            return 'Your pass allows ' . count($docs) . ' different documents a day, and you have reached that today. Your pass continues tomorrow.';
        }
    }
    return '';
}

/** Records a delivery unless it is a repeat of the same document to the same network within 2 minutes. */
function access_log(array $o, array $doc, string $mode): void
{
    $recent = db_val('SELECT id FROM download_logs WHERE order_id = ? AND document_id = ? AND ip = ? AND created_at > (NOW() - INTERVAL 2 MINUTE) LIMIT 1', [$o['id'], $doc['id'], client_ip()]);
    if ($recent) { return; }
    db_insert('INSERT INTO download_logs (token_id, document_id, order_id, type, ip, user_agent) VALUES (NULL, ?, ?, \'paid\', ?, ?)',
        [$doc['id'], $o['id'], client_ip(), mb_substr(($mode === 'file' ? '[reader] ' : '') . ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)]);
    db_exec('UPDATE documents SET paid_downloads = paid_downloads + 1, updated_at = updated_at WHERE id = ?', [$doc['id']]);
}

/** Is this request only a part of a file that was already counted (a resumed download / a later Range chunk)? */
function request_is_continuation(): bool
{
    $range = (string)($_SERVER['HTTP_RANGE'] ?? '');
    return $range !== '' && !preg_match('/^bytes=0-/', $range);
}

/**
 * Sends a file with Range support (resumable downloads; PDF readers). $inline shows it in the browser instead of
 * saving it. Never returns.
 */
function deliver_file(string $path, string $name, string $mime, bool $inline): void
{
    $size = (int)filesize($path);
    $start = 0; $end = $size - 1; $partial = false;
    if (preg_match('/^bytes=(\d*)-(\d*)$/', (string)($_SERVER['HTTP_RANGE'] ?? ''), $m) && $size > 0) {
        if ($m[1] === '' && $m[2] !== '') { $start = max(0, $size - (int)$m[2]); }
        else { $start = (int)$m[1]; if ($m[2] !== '') { $end = min($end, (int)$m[2]); } }
        if ($start > $end || $start >= $size) { header('HTTP/1.1 416 Range Not Satisfiable'); header('Content-Range: bytes */' . $size); exit; }
        $partial = true;
    }
    while (ob_get_level() > 0) { ob_end_clean(); }
    if ($partial) { http_response_code(206); header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size); }
    header('Content-Type: ' . $mime);
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"; filename*=UTF-8\'\'' . rawurlencode($name));
    header('Content-Length: ' . ($end - $start + 1));
    header('Accept-Ranges: bytes');
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: private, no-store, max-age=0');
    if ($inline) { header("Content-Security-Policy: sandbox; default-src 'none'; img-src data:; style-src 'unsafe-inline'"); }
    header_remove('Pragma');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') { exit; }
    @set_time_limit(0); ignore_user_abort(false);
    $fh = fopen($path, 'rb');
    if ($fh) {
        fseek($fh, $start); $left = $end - $start + 1;
        while ($left > 0 && !feof($fh)) { $chunk = fread($fh, (int)min(1048576, $left)); if ($chunk === false) { break; } echo $chunk; $left -= strlen($chunk); flush(); if (connection_aborted()) { break; } }
        fclose($fh);
    }
    exit;
}

/**
 * The file the built-in reader can show for a document: PDFs and images as they are; Word files converted to PDF once
 * (LibreOffice) and cached next to the originals. Returns [path, mime, name] or null when it cannot be shown.
 */
function reader_source(array $doc): ?array
{
    $ext = strtolower((string)$doc['file_ext']); $path = doc_private_path($doc);
    if ($ext === 'pdf') { return [$path, 'application/pdf', doc_download_name($doc)]; }
    if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) { return [$path, doc_mime($ext), doc_download_name($doc)]; }
    if (in_array($ext, ['doc', 'docx'], true)) {
        $cacheDir = rtrim(PRIVATE_DIR, '/\\') . '/reader-cache';
        $pdf = $cacheDir . '/' . preg_replace('/[^A-Za-z0-9]/', '', (string)$doc['file_name']) . '.pdf';
        if (is_file($pdf) && filemtime($pdf) >= filemtime($path)) { return [$pdf, 'application/pdf', slugify((string)$doc['title'], 80) . '.pdf']; }
        require_once __DIR__ . '/preview.php';
        if (!is_dir($cacheDir)) { @mkdir($cacheDir, 0775, true); }
        $tmp = rtrim(UPLOAD_DIR, '/\\') . '/temporary/reader-' . bin2hex(random_bytes(6));
        @mkdir($tmp, 0775, true);
        $out = function_exists('preview_office_to_pdf') ? preview_office_to_pdf($path, $tmp) : '';
        if ($out !== '' && is_file($out)) { @rename($out, $pdf); }
        if (function_exists('preview_rrmdir')) { preview_rrmdir($tmp); }
        if (is_file($pdf)) { return [$pdf, 'application/pdf', slugify((string)$doc['title'], 80) . '.pdf']; }
    }
    return null;
}

/** Can the reader show this kind of file at all (before trying a conversion)? */
function reader_supports(array $doc): bool
{
    $ext = strtolower((string)$doc['file_ext']);
    if (in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true)) { return true; }
    if (in_array($ext, ['doc', 'docx'], true)) {
        require_once __DIR__ . '/preview.php';
        return preview_exec_ok() && (preview_which('soffice') !== '' || preview_which('libreoffice') !== '');
    }
    return false;
}

// ============================================================================
// IN-APP BROWSERS (Facebook, WhatsApp, Instagram, TikTok...) — they often cannot save files
// ============================================================================

/** Name of the in-app browser this request comes from, or ''. */
function in_app_browser(): string
{
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    $apps = ['FBAN' => 'Facebook', 'FBAV' => 'Facebook', 'FB_IAB' => 'Facebook', 'Instagram' => 'Instagram', 'WhatsApp' => 'WhatsApp', 'musical_ly' => 'TikTok',
        'BytedanceWebview' => 'TikTok', 'TikTok' => 'TikTok', 'Snapchat' => 'Snapchat', 'Line/' => 'LINE', 'Twitter' => 'X (Twitter)', 'LinkedInApp' => 'LinkedIn', 'Telegram' => 'Telegram', 'Opera Mini' => 'Opera Mini'];
    foreach ($apps as $needle => $name) { if (stripos($ua, $needle) !== false) { return $name; } }
    if (preg_match('/Android.*; wv\)/', $ua)) { return 'an app'; }
    return '';
}

function is_android(): bool { return stripos((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 'Android') !== false; }

/** Banner with "Open in Chrome" (Android intent) + copy link, shown on pages where the buyer downloads. */
function in_app_notice_html(string $pageUrl): string
{
    $app = in_app_browser();
    if ($app === '') { return ''; }
    $h = '<div class="alert alert-warn inapp-note">⚠️ <strong>You are inside ' . e($app) . '’s built-in browser.</strong> It may not save downloads. '
       . 'Use <strong>📖 Read online</strong> below, or open this page in your normal browser:';
    $h .= '<div class="inapp-actions">';
    if (is_android()) {
        $p = parse_url($pageUrl);
        $intent = 'intent://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '') . ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '')
                . '#Intent;scheme=' . ($p['scheme'] ?? 'https') . ';package=com.android.chrome;S.browser_fallback_url=' . rawurlencode($pageUrl) . ';end';
        $h .= '<a class="btn-classic success btn-sm" href="' . e($intent) . '">🌐 OPEN IN CHROME</a>';
    }
    $h .= '<button type="button" class="btn-classic btn-sm" data-copy="' . e($pageUrl) . '">📋 COPY LINK</button></div>';
    $h .= '<div class="help">iPhone: tap <strong>⋯</strong> or the share icon, then <strong>Open in Safari</strong>.</div></div>';
    return $h;
}

// ============================================================================
// ALL-ACCESS PASS (time-limited, never auto-renews)
// ============================================================================

/**
 * Subscription plans (Admin → Subscriptions → Plans), active ones, cheapest first. Empty when subscriptions are off.
 * Returns [plan_id => ['id','days','price','name','docs_per_day','description','features' => [],'badge']].
 */
function pass_plans(bool $includeInactive = false): array
{
    static $cache = [];
    $k = $includeInactive ? 'all' : 'active';
    if (isset($cache[$k])) { return $cache[$k]; }
    if (!$includeInactive && setting('pass_enabled', '0') !== '1') { return $cache[$k] = []; }
    $out = [];
    try { $rows = db_all('SELECT * FROM plans' . ($includeInactive ? '' : ' WHERE active = 1') . ' ORDER BY sort_order, price, id'); } catch (PDOException $e) { $rows = []; }
    foreach ($rows as $r) {
        $out[(int)$r['id']] = ['id' => (int)$r['id'], 'days' => (int)$r['days'], 'price' => (float)$r['price'], 'name' => (string)$r['name'],
            'docs_per_day' => (int)$r['docs_per_day'] ?: (int)setting('pass_daily_docs', 10), 'description' => (string)$r['description'],
            'features' => array_values(array_filter(array_map('trim', preg_split('/\R/', (string)$r['features'])))), 'badge' => (string)$r['badge'], 'active' => (int)$r['active']];
    }
    return $cache[$k] = $out;
}

function plan_get(int $id): ?array { $all = pass_plans(true); return $all[$id] ?? null; }

/** Plan by id, or (old links: payment.php?pass=7) by number of days. Active plans only. */
function plan_find(int $idOrDays): ?array
{
    $plans = pass_plans();
    if (isset($plans[$idOrDays])) { return $plans[$idOrDays]; }
    foreach ($plans as $p) { if ($p['days'] === $idOrDays) { return $p; } }
    return null;
}

/** Different documents a day a subscription allows (its plan's limit, else the site default). */
function order_docs_per_day(array $o): int
{
    if (!empty($o['plan_id']) && ($p = plan_get((int)$o['plan_id']))) { return max(1, $p['docs_per_day']); }
    return max(1, (int)setting('pass_daily_docs', 10));
}

/** "Day" / "7 days" / "Monthly" style period label. */
function plan_period(int $days): string
{
    $named = [1 => '1 day', 7 => '1 week', 14 => '2 weeks', 30 => '1 month', 31 => '1 month', 90 => '3 months', 91 => '3 months', 180 => '6 months', 182 => '6 months', 365 => '1 year', 366 => '1 year'];
    return $named[$days] ?? $days . ' days';
}

/** The subscription this visitor has now (device + account): the active one that ends last, or null. */
function subscription_current(): ?array { return library_active_pass(); }

/** Subscription history of this visitor (all pass orders, paid or not), newest first. */
function subscription_history(): array
{
    return array_values(array_filter(library_orders(), 'order_is_pass'));
}

function pass_label(array $o): string
{
    if (!order_is_pass($o)) { return ''; }
    if (!order_access_active($o)) { return 'Ended ' . fmt_date($o['access_until']); }
    $left = strtotime((string)$o['access_until']) - time();
    return $left > 86400 ? 'Active · ' . (int)ceil($left / 86400) . ' days left (until ' . fmt_date($o['access_until']) . ')' : 'Active · ends ' . fmt_date($o['access_until'], true);
}

// ============================================================================
// RECOVERY HELPERS
// ============================================================================

/**
 * Finds the order an M-Pesa receipt paid — locally, or by asking the Hub which invoice the transaction belongs to —
 * and confirms it (validating with the Hub exactly like the payment pages do). Returns the PAID order or null.
 */
function order_find_by_receipt(string $receipt): ?array
{
    $receipt = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $receipt));
    if (!preg_match('/^[A-Z0-9]{8,12}$/', $receipt)) { return null; }
    $o = db_row('SELECT * FROM orders WHERE mpesa_receipt = ?', [$receipt]);
    if ($o) { return $o['status'] === 'paid' ? $o : null; }
    if (!hub_configured()) { return null; }
    $r = hub_request('GET', '/transactions/' . rawurlencode($receipt), null, '', 'recover:' . $receipt, 10);
    if (!$r['ok'] || !$r['json']) { return null; }
    $tx = hub_normalize($r['json']);
    foreach ($tx['ids'] as $id) {
        $cand = db_row('SELECT * FROM orders WHERE UPPER(invoice_ref) = ? OR UPPER(hub_invoice_id) = ? OR UPPER(hub_reference) = ? OR order_code = ? ORDER BY id DESC LIMIT 1', [$id, $id, $id, $id]);
        if ($cand) {
            if ($cand['status'] !== 'paid') { order_confirm_receipt($cand, $receipt); $cand = order_get((int)$cand['id']); }
            if ($cand['status'] !== 'paid') { $cand = order_refresh($cand, true); }
            return $cand['status'] === 'paid' ? $cand : null;
        }
    }
    return null;
}

// ============================================================================
// CONTRIBUTOR REWARDS ("share a document, get premium access")
// ============================================================================

/**
 * Gives the contributor of a newly published document a free All-Access Pass (Settings → Sales & access →
 * "Reward per published contribution", 0 = off) and emails them the link. Returns the pass order or null.
 */
function contribution_reward(array $c): ?array
{
    $days = (int)setting('contrib_reward_days', 0);
    if ($days < 1 || setting('pass_enabled', '0') !== '1') { return null; }
    if (db_val("SELECT id FROM orders WHERE source = 'reward' AND customer_name = ? LIMIT 1", ['contribution #' . (int)$c['id']])) { return null; }   // once per contribution
    $site = setting('site_name', 'PATADOCS');
    $o = order_create(['type' => 'pass', 'id' => $days, 'title' => $site . ' ' . $days . '-day subscription (contributor reward)', 'amount' => 0, 'currency' => setting('currency', 'KES')],
        normalize_phone((string)$c['contributor_phone']), (string)$c['contributor_email'], 'contribution #' . (int)$c['id'], null);
    db_exec("UPDATE orders SET status = 'paid', paid_at = NOW(), access_until = (NOW() + INTERVAL ? DAY), source = 'reward', hub_status = 'contributor reward', expires_at = NULL WHERE id = ?", [$days, $o['id']]);
    $o = order_get((int)$o['id']);
    send_mail((string)$c['contributor_email'], 'Thank you! Your free ' . $days . '-day premium subscription', implode("\n", [
        'Hello ' . $c['contributor_name'] . ',', '',
        'Your document "' . $c['title'] . '" is now published on ' . $site . '. Thank you for sharing it!', '',
        'As a thank-you, here is a free ' . $days . '-day premium subscription — every premium document, until ' . fmt_date($o['access_until']) . ':',
        order_page_url($o), '', 'Open the link on your phone: the pass is saved there in My Library.', '', 'Share more documents: ' . page_url('contribute'), '', $site]));
    return $o;
}
