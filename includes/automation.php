<?php
/**
 * PATADOCS — the automated jobs (scheduled by includes/jobs.php). Each returns a one-line summary for the log.
 * Every job works in small batches so a run never takes long; whatever is left is picked up on the next run.
 */
require_once __DIR__ . '/preview.php';
require_once __DIR__ . '/payment_hub.php';
require_once __DIR__ . '/indexnow.php';
require_once __DIR__ . '/reviews.php';

// ============================================================================
// PAYMENTS
// ============================================================================

function job_payments(): string
{
    if (!hub_configured()) { return 'Payment Hub not configured — skipped.'; }
    // Unpaid orders, least-recently-checked first (so a busy day of abandoned "Buy" clicks can never starve a real payment):
    //   pending < 2 days old · expired/failed in the last 3 days (a PayBill payment can arrive late) · and with a back-off,
    //   so young orders are asked often and older ones every 30 minutes.
    $rows = db_all("SELECT o.*, (SELECT MAX(p.last_checked_at) FROM payments p WHERE p.order_id = o.id) AS checked
                    FROM orders o WHERE o.hub_reference IS NOT NULL AND o.created_at < (NOW() - INTERVAL 1 MINUTE)
                    AND ((o.status = 'pending' AND o.created_at > (NOW() - INTERVAL 2 DAY)) OR (o.status IN ('expired', 'failed') AND o.created_at > (NOW() - INTERVAL 3 DAY)))
                    HAVING checked IS NULL OR checked < (NOW() - INTERVAL IF(o.created_at > NOW() - INTERVAL 1 HOUR, 2, IF(o.created_at > NOW() - INTERVAL 6 HOUR, 10, 30)) MINUTE)
                    ORDER BY checked IS NOT NULL, checked ASC, o.id DESC LIMIT 60");
    $paid = 0; $expired = 0; $t0 = microtime(true);
    foreach ($rows as $o) {
        unset($o['checked']);
        $n = order_refresh($o, true);
        if ($n['status'] === 'paid') { $paid++; } elseif ($n['status'] === 'expired' && $o['status'] === 'pending') { $expired++; }
        if (microtime(true) - $t0 > 20) { break; }                     // stay inside the run budget; the rest go next time
    }
    // Orders whose invoice was never created can't be paid: close them once they expire
    $expired += db_exec("UPDATE orders SET status = 'expired' WHERE status = 'pending' AND hub_reference IS NULL AND expires_at < NOW()");
    return 'Checked ' . count($rows) . ' order(s): ' . $paid . ' confirmed paid, ' . $expired . ' expired.';
}

// ============================================================================
// DOCUMENT TEXT EXTRACTION
// ============================================================================

/** Runs a CLI tool (with a timeout when available) and returns its stdout, or null. */
function auto_cmd_output(string $cmd, int $timeout = 60): ?string
{
    if (!preview_exec_ok()) { return null; }
    $to = preview_which('timeout');
    $out = []; $rc = 1;
    @exec(($to !== '' ? escapeshellarg($to) . ' ' . $timeout . ' ' : '') . $cmd . ' 2>/dev/null', $out, $rc);
    return $rc === 0 ? implode("\n", $out) : null;
}

/** Text inside a document file: ['status' => ok|empty|unsupported|failed, 'text' => string]. */
function doc_extract_text(array $d): array
{
    $path = doc_private_path($d);
    if (empty($d['file_name']) || !is_file($path)) { return ['status' => 'failed', 'text' => '']; }
    $ext = strtolower((string)$d['file_ext']); $text = null;
    if ($ext === 'pdf' && ($bin = preview_which('pdftotext')) !== '') {
        $text = auto_cmd_output(escapeshellarg($bin) . ' -l 30 -enc UTF-8 -q ' . escapeshellarg($path) . ' -');   // form feeds (\f) mark the pages
    } elseif ($ext === 'docx' && class_exists('ZipArchive')) {
        $z = new ZipArchive();
        if ($z->open($path) === true) {
            $xml = (string)$z->getFromName('word/document.xml'); $z->close();
            $xml = preg_replace('#</w:p>|<w:br[^>]*/>|<w:tab[^>]*/>#', "\n", $xml);
            $text = html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
        }
    } elseif ($ext === 'doc' && ($bin = preview_which('antiword')) !== '') {
        $text = auto_cmd_output(escapeshellarg($bin) . ' ' . escapeshellarg($path));
    } elseif (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) && ($bin = preview_which('tesseract')) !== '') {
        $text = auto_cmd_output(escapeshellarg($bin) . ' ' . escapeshellarg($path) . ' - -l eng', 120);   // OCR
    } else {
        return ['status' => 'unsupported', 'text' => ''];
    }
    if ($text === null) { return ['status' => 'failed', 'text' => '']; }
    $text = preg_replace('/[^\P{C}\n\f]+/u', ' ', (string)$text);              // control characters (page breaks kept)
    $text = trim(preg_replace(['/[ \t\x{00A0}]+/u', '/\n[ ]*\n+/u', '/\s*\f\s*/u'], [' ', "\n", "\f"], $text));
    $text = mb_substr($text, 0, 60000);
    return ['status' => mb_strlen(preg_replace('/\s+/u', '', $text)) >= 40 ? 'ok' : 'empty', 'text' => $text];
}

function job_content(): string
{
    $rows = db_all("SELECT * FROM documents WHERE content_status = 'none' AND file_name IS NOT NULL ORDER BY (status = 'published') DESC, id DESC LIMIT 5");
    $ok = 0; $other = [];
    foreach ($rows as $d) {
        $r = doc_extract_text($d);
        db_exec('UPDATE documents SET content_text = ?, content_status = ?, updated_at = updated_at WHERE id = ?', [$r['text'] !== '' ? $r['text'] : null, $r['status'], $d['id']]);
        if ($r['status'] === 'ok') { content_enrich((int)$d['id']); }
        doc_rebuild_search((int)$d['id']);
        if ($r['status'] === 'ok') { $ok++; } else { $other[$r['status']] = ($other[$r['status']] ?? 0) + 1; }
    }
    $left = (int)db_val("SELECT COUNT(*) FROM documents WHERE content_status = 'none' AND file_name IS NOT NULL");
    $o = []; foreach ($other as $k => $n) { $o[] = $n . ' ' . $k; }
    return 'Read ' . $ok . ' document(s)' . ($o ? ' (' . implode(', ', $o) . ')' : '') . '; ' . $left . ' waiting.';
}

/**
 * After a document's text is read: key points (always refreshed), and — only where the admin left them EMPTY — a factual
 * description and tags. Gives every document page real, unique text (search engines, AdSense) with no manual work.
 */
function content_enrich(int $docId): array
{
    $d = doc_get($docId);
    if (!$d || ($d['content_status'] ?? '') !== 'ok') { return []; }
    $done = [];
    $kp = doc_key_points((string)$d['content_text'], 5);
    db_exec('UPDATE documents SET key_points = ?, updated_at = updated_at WHERE id = ?', [$kp ? implode("\n", $kp) : null, $docId]);
    if ($kp) { $done[] = 'key points'; }
    if (setting('auto_describe', '1') === '1' && trim(strip_tags((string)$d['description'])) === '') {
        db_exec('UPDATE documents SET description = ? WHERE id = ?', [doc_auto_description($d), $docId]);
        $done[] = 'description';
    }
    if (setting('auto_tags', '1') === '1' && !tags_get($docId) && ($tags = doc_auto_tags($d))) { tags_save($docId, implode(', ', $tags)); $done[] = 'tags'; }
    return $done;
}

/** Back-fills key points / descriptions / tags for documents read before this feature existed (a few per run). */
function job_enrich(): string
{
    $rows = db_all("SELECT id FROM documents WHERE content_status = 'ok' AND key_points IS NULL AND status IN ('published', 'draft', 'pending_review') ORDER BY (status = 'published') DESC, id DESC LIMIT 20");
    $n = 0; foreach ($rows as $r) { if (content_enrich((int)$r['id'])) { doc_rebuild_search((int)$r['id']); $n++; } }
    // Text read by older versions has no page breaks: re-read those PDFs once so "Read the first pages" matches the preview
    $old = db_exec("UPDATE documents SET content_status = 'none' WHERE content_status = 'ok' AND file_ext = 'pdf' AND pages > 1 AND content_text NOT LIKE CONCAT('%', CHAR(12), '%') LIMIT 20");
    return $n . ' document(s) enriched' . ($old ? '; ' . $old . ' queued to be re-read with page breaks' : '') . '.';
}

/**
 * File health: a published document whose original file is missing means buyers pay and get nothing. Checks every
 * file, flags problems (documents.file_ok), alerts the admin (dashboard + daily report) and logs it.
 */
function job_health(): string
{
    $bad = []; $fixed = 0;
    foreach (db_all("SELECT id, title, file_name, file_size, file_ok FROM documents WHERE status = 'published'") as $d) {
        $path = rtrim(PRIVATE_DIR, '/\\') . '/' . basename((string)$d['file_name']);
        $ok = $d['file_name'] && is_file($path) && is_readable($path) && filesize($path) > 0;
        if (!$ok) { $bad[] = '#' . $d['id'] . ' ' . $d['title']; }
        if ((int)$d['file_ok'] !== (int)$ok) { db_exec('UPDATE documents SET file_ok = ?, updated_at = updated_at WHERE id = ?', [$ok ? 1 : 0, $d['id']]); if ($ok) { $fixed++; } }
    }
    set_setting('health_missing_files', (string)count($bad));
    if ($bad) {
        log_error('File health: ' . count($bad) . ' published document(s) have no file on disk: ' . implode('; ', array_slice($bad, 0, 10)));
        throw new RuntimeException(count($bad) . ' published document(s) are missing their file — buyers cannot download them: ' . implode('; ', array_slice($bad, 0, 5)) . (count($bad) > 5 ? '…' : '') . ' Re-upload them in Documents (filter "File missing").');
    }
    return 'All published files are present' . ($fixed ? ' (' . $fixed . ' fixed since last check)' : '') . '.';
}

// ============================================================================
// AUTO-SEO
// ============================================================================

function job_seo(): string
{
    if (setting('auto_seo', '1') !== '1') { return 'Auto-SEO is off.'; }
    // Only fills EMPTY fields — anything an admin typed is never overwritten.
    $rows = db_all("SELECT * FROM documents WHERE status = 'published' AND (
                        ((meta_description IS NULL OR meta_description = '') AND CHAR_LENGTH(COALESCE(description, '')) < 120)
                        OR seo_keywords IS NULL OR seo_keywords = '')
                    ORDER BY id DESC LIMIT 50");
    $changed = [];
    foreach ($rows as $d) {
        $pairs = [];
        foreach (meta_display((int)$d['id']) as $m) { $pairs[$m['label']] = $m['value']; }
        $s = seo_suggest((string)$d['title'], $d['category_id'] ? (int)$d['category_id'] : null, $pairs, (string)$d['doc_type'], (int)$d['is_free'] === 1);
        $set = []; $vals = [];
        if (trim((string)$d['meta_description']) === '' && mb_strlen(trim((string)$d['description'])) < 120) {
            $ex = doc_content_excerpt($d, 45);
            $t = trim((string)$d['title']);
            if ($ex !== '' && mb_strlen($ex) > 40) {
                // the file usually opens with its own title: then its first lines already read well on their own
                $ex = excerpt(mb_stripos($ex, $t) === 0 ? $ex : $t . ' — ' . $ex, 158);
            }
            $set[] = 'meta_description = ?';
            $vals[] = $ex !== '' && mb_strlen($ex) > 40 ? $ex : $s['meta_description'];
        }
        if (trim((string)$d['seo_keywords']) === '') { $set[] = 'seo_keywords = ?'; $vals[] = $s['keywords']; }
        if (!$set) { continue; }
        $vals[] = $d['id'];
        db_exec('UPDATE documents SET ' . implode(', ', $set) . ' WHERE id = ?', $vals);
        doc_rebuild_search((int)$d['id']);
        $changed[] = doc_url($d);
    }
    if ($changed) { indexnow_ping($changed); }
    return count($changed) . ' document(s) given meta descriptions / keywords.';
}

// ============================================================================
// PREVIEWS
// ============================================================================

function job_previews(): string
{
    if (setting('preview_enabled', '1') !== '1') { return 'Automatic previews are off.'; }
    $rows = db_all("SELECT id FROM documents WHERE status = 'published' AND preview_status = 'none' AND file_name IS NOT NULL ORDER BY id DESC LIMIT 3");
    $ok = 0;
    foreach ($rows as $r) {
        $res = preview_generate((int)$r['id']);
        if (!empty($res['ok'])) { $ok++; }
        // some failures (missing file, no GD, unwritable folder) return early without a status: mark them so the
        // same documents are not retried forever while newer ones wait behind them
        else { db_exec("UPDATE documents SET preview_status = 'failed' WHERE id = ? AND preview_status = 'none'", [$r['id']]); }
    }
    return 'Generated ' . $ok . ' of ' . count($rows) . ' missing preview(s).';
}

// ============================================================================
// REVIEW REQUESTS
// ============================================================================

function job_review_requests(): string
{
    $days = max(1, min(30, (int)setting('reviews_ask_days', 2)));
    if (setting('reviews_ask', '1') !== '1') { return 'Review requests are off.'; }
    $rows = db_all("SELECT * FROM orders WHERE status = 'paid' AND email IS NOT NULL AND email <> '' AND review_asked_at IS NULL
                    AND paid_at < (NOW() - INTERVAL $days DAY) AND paid_at > (NOW() - INTERVAL " . ($days + 14) . " DAY) ORDER BY id LIMIT 20");
    $sent = 0; $failed = 0;
    foreach ($rows as $o) {
        db_exec('UPDATE orders SET review_asked_at = NOW() WHERE id = ?', [$o['id']]);    // mark first: never email twice
        $docs = review_pending_docs($o);
        if (!$docs) { continue; }
        $link = url('payment-success.php?' . order_qs($o)) . '#rate';
        $body = "Hello" . ($o['customer_name'] ? ' ' . $o['customer_name'] : '') . ",\n\nThank you for your purchase on " . setting('site_name', 'PATADOCS') . ".\n\n"
            . 'How did you find ' . (count($docs) === 1 ? '"' . $docs[0]['title'] . '"' : 'your documents') . "? A quick star rating helps other teachers, students and businesses choose the right document.\n\n"
            . "Rate it here (takes 10 seconds):\n" . $link . "\n\nInvoice: " . order_ref($o) . "\n\n" . setting('site_name', 'PATADOCS');
        if (send_mail((string)$o['email'], 'How was your document? ⭐', $body)) { $sent++; } else { $failed++; }
    }
    if ($failed && !$sent) { throw new RuntimeException($failed . ' review request email(s) could not be sent — check that this server can send mail (PHP mail()).'); }
    return 'Asked ' . $sent . ' buyer(s) for a review.' . ($failed ? ' ' . $failed . ' email(s) failed.' : '');
}

// ============================================================================
// SEARCH VOCABULARY ("Did you mean…")
// ============================================================================

function job_vocab(): string
{
    $freq = [];
    $add = function ($text, int $w = 1) use (&$freq) {
        foreach (preg_split('/[\s\/\-]+/u', search_norm((string)$text)) as $word) {
            $word = trim($word, " .'&");
            if (mb_strlen($word) >= 3 && mb_strlen($word) <= 60 && preg_match('/^\p{L}+$/u', $word)) { $freq[$word] = ($freq[$word] ?? 0) + $w; }
        }
    };
    foreach (db_all("SELECT title, doc_type FROM documents WHERE status = 'published'") as $r) { $add($r['title'], 3); $add($r['doc_type'], 2); }
    foreach (db_all('SELECT name FROM tags') as $r) { $add($r['name'], 2); }
    foreach (cats_all() as $c) { if ($c['status'] === 'active') { $add($c['name'], 4); } }
    foreach (db_all("SELECT title FROM collections WHERE status = 'published'") as $r) { $add($r['title'], 2); }
    foreach (db_all('SELECT term, canonical FROM search_synonyms') as $r) { $add($r['term'], 2); $add($r['canonical'], 2); }
    // Words from inside documents count only once they are common (avoids learning typos from the files)
    foreach (db_all("SELECT content_text FROM documents WHERE status = 'published' AND content_status = 'ok' ORDER BY id DESC LIMIT 2000") as $r) {
        $local = [];
        foreach (preg_split('/[\s\/\-]+/u', search_norm(mb_substr((string)$r['content_text'], 0, 4000))) as $w) { $w = trim($w, " .'&"); if (mb_strlen($w) >= 4 && mb_strlen($w) <= 60 && preg_match('/^\p{L}+$/u', $w)) { $local[$w] = true; } }
        foreach (array_keys($local) as $w) { $freq['~' . $w] = ($freq['~' . $w] ?? 0) + 1; }
    }
    foreach ($freq as $k => $n) { if ($k[0] === '~') { unset($freq[$k]); $w = substr($k, 1); if ($n >= 3) { $freq[$w] = ($freq[$w] ?? 0) + $n; } } }

    $pdo = db(); $pdo->beginTransaction();
    try {
        db_exec('DELETE FROM search_vocab');
        foreach (array_chunk($freq, 400, true) as $chunk) {
            $ph = []; $vals = [];
            foreach ($chunk as $w => $n) { $ph[] = '(?, ?, ?, ?)'; array_push($vals, $w, $n, min(255, mb_strlen($w)), mb_substr($w, 0, 1)); }
            // words that only differ by accents are equal under the table's collation: merge them instead of failing
            db_exec('INSERT INTO search_vocab (word, freq, len, first) VALUES ' . implode(', ', $ph) . ' ON DUPLICATE KEY UPDATE freq = freq + VALUES(freq)', $vals);
        }
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    return 'Learned ' . count($freq) . ' search words.';
}

// ============================================================================
// DAILY REPORT
// ============================================================================

function digest_recipient(): string
{
    foreach ([setting('digest_email'), setting('site_email')] as $e) { if (filter_var($e, FILTER_VALIDATE_EMAIL)) { return (string)$e; } }
    return (string)db_val("SELECT email FROM admin_users WHERE role = 'SUPER_ADMIN' AND status = 'active' ORDER BY id LIMIT 1");
}

function job_digest(): string
{
    if (setting('digest_on', '1') !== '1') { return 'Daily report is off.'; }
    $to = digest_recipient();
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) { return 'No recipient: set a contact email in Settings → General.'; }
    $site = setting('site_name', 'PATADOCS');
    $y = db_row("SELECT COUNT(*) n, COALESCE(SUM(amount), 0) s FROM orders WHERE status = 'paid' AND paid_at >= CURDATE() - INTERVAL 1 DAY AND paid_at < CURDATE()");
    $w = db_row("SELECT COUNT(*) n, COALESCE(SUM(amount), 0) s FROM orders WHERE status = 'paid' AND paid_at >= CURDATE() - INTERVAL 7 DAY");
    $top = db_all("SELECT norm_query q, COUNT(*) c FROM search_logs WHERE created_at >= NOW() - INTERVAL 7 DAY GROUP BY norm_query ORDER BY c DESC LIMIT 10");
    $zero = db_all("SELECT norm_query q, COUNT(*) c FROM search_logs WHERE results = 0 AND created_at >= NOW() - INTERVAL 7 DAY GROUP BY norm_query HAVING c >= 2 ORDER BY c DESC LIMIT 10");
    $best = db_all("SELECT item_title t, COUNT(*) c, SUM(amount) s FROM orders WHERE status = 'paid' AND paid_at >= NOW() - INTERVAL 7 DAY GROUP BY item_title ORDER BY s DESC LIMIT 5");
    $q = [
        'contributions to review' => (int)db_val("SELECT COUNT(*) FROM contributions WHERE status IN ('pending','under_review')"),
        'document requests' => (int)db_val("SELECT COUNT(*) FROM document_requests WHERE status = 'new'"),
        'document reports' => (int)db_val("SELECT COUNT(*) FROM document_reports WHERE status = 'new'"),
        'reviews to approve' => (int)db_val("SELECT COUNT(*) FROM document_reviews WHERE status = 'pending'"),
    ];
    $failing = [];
    foreach (jobs_state() as $n => $st) { if (empty($st['ok'])) { $failing[] = $n . ': ' . ($st['msg'] ?? ''); } }

    $L = [$site . ' — daily report for ' . date('l j F Y', strtotime('-1 day')), str_repeat('=', 50), '',
        'SALES', '  Yesterday: ' . (int)$y['n'] . ' paid order(s), ' . money($y['s']), '  Last 7 days: ' . (int)$w['n'] . ' paid order(s), ' . money($w['s']), ''];
    if ($best) { $L[] = 'BEST SELLERS (7 days)'; foreach ($best as $b) { $L[] = '  ' . $b['t'] . ' — ' . (int)$b['c'] . ' sold, ' . money($b['s']); } $L[] = ''; }
    if ($top) { $L[] = 'TOP SEARCHES (7 days)'; foreach ($top as $t) { $L[] = '  ' . $t['q'] . ' (' . (int)$t['c'] . ')'; } $L[] = ''; }
    if ($zero) { $L[] = 'SEARCHES WITH NO RESULTS — documents people want that you don\'t have yet'; foreach ($zero as $t) { $L[] = '  ' . $t['q'] . ' (' . (int)$t['c'] . ' searches)'; } $L[] = ''; }
    $L[] = 'WAITING FOR YOU'; foreach ($q as $k => $n) { $L[] = '  ' . $n . ' ' . $k; } $L[] = '';
    if ($failing) { $L[] = 'AUTOMATION PROBLEMS'; foreach ($failing as $f) { $L[] = '  ' . $f; } $L[] = ''; }
    $L[] = 'Admin: ' . url('admin/');
    $L[] = 'Switch this email off in Admin → Automation.';
    if (!send_mail($to, $site . ' daily report: ' . money($y['s']) . ' yesterday', implode("\n", $L))) { throw new RuntimeException('Could not email the report to ' . $to . ' — check that this server can send mail (PHP mail()).'); }
    return 'Report sent to ' . $to . '.';
}

// ============================================================================
// HOUSEKEEPING
// ============================================================================

function job_cleanup(): string
{
    $n = [];
    $n['rate limits'] = db_exec('DELETE FROM rate_limits WHERE created_at < (NOW() - INTERVAL 1 DAY)');
    $n['expired links'] = db_exec("UPDATE download_tokens SET status = 'expired' WHERE status = 'active' AND expires_at < NOW()");
    $n['old webhook events'] = db_exec('DELETE FROM webhook_events WHERE created_at < (NOW() - INTERVAL 180 DAY)');
    $n['old job logs'] = db_exec('DELETE FROM job_runs WHERE created_at < (NOW() - INTERVAL 30 DAY)');
    $n['old Hub API log entries'] = db_exec('DELETE FROM hub_log WHERE created_at < (NOW() - INTERVAL 14 DAY)');
    $n['expired sign-in tokens'] = db_exec('DELETE FROM user_tokens WHERE expires_at < NOW() OR (used_at IS NOT NULL AND used_at < (NOW() - INTERVAL 1 DAY))');
    $files = 0;
    $tmp = rtrim(UPLOAD_DIR, '/\\') . '/temporary';
    if (is_dir($tmp)) {
        foreach (new DirectoryIterator($tmp) as $f) {
            if ($f->isDot() || in_array($f->getFilename(), ['.htaccess', 'index.html', 'cache'], true)) { continue; }
            if ($f->getMTime() < time() - 86400) { $f->isDir() ? preview_rrmdir($f->getPathname()) : @unlink($f->getPathname()); $files++; }
        }
    }
    $n['temporary files'] = $files;
    $out = []; foreach ($n as $k => $v) { if ($v) { $out[] = $v . ' ' . $k; } }
    return $out ? 'Removed/updated: ' . implode(', ', $out) . '.' : 'Nothing to clean.';
}

/** Scheduled articles that went live since the last run → IndexNow + fresh cached lists. */
function job_blog(): string
{
    if (!blog_enabled()) { return 'Blog is off.'; }
    $since = (string)(setting('blog_live_checked') ?: date('Y-m-d H:i:s', time() - 900));
    $now = date('Y-m-d H:i:s');
    $rows = db_all("SELECT slug, robots_noindex FROM blog_posts WHERE status = 'published' AND published_at > ? AND published_at <= ?", [$since, $now]);
    set_setting('blog_live_checked', $now);
    if (!$rows) { return 'No scheduled article went live.'; }
    cache_flush();
    $urls = [];
    foreach ($rows as $r) { if (!(int)$r['robots_noindex']) { $urls[] = post_url($r); } }
    if ($urls) { require_once __DIR__ . '/indexnow.php'; $urls[] = blog_url(); indexnow_ping($urls); }
    return count($rows) . ' scheduled article(s) went live' . ($urls ? ' and were sent to IndexNow.' : '.');
}


// ============================================================================
// RECOVERY REQUESTS — keep searching for the customer
// ============================================================================

function job_recovery(): string
{
    $t0 = time(); $found = 0; $tried = 0; $closed = 0;
    // Older than 3 days and still not found: leave it to the admin (it stays open in Sales → Recovery)
    foreach (db_all("SELECT * FROM recovery_requests WHERE status = 'open' AND created_at > (NOW() - INTERVAL 3 DAY)
                     AND (last_try_at IS NULL OR last_try_at < (NOW() - INTERVAL 8 MINUTE)) ORDER BY last_try_at IS NOT NULL, last_try_at LIMIT 40") as $r) {
        if (time() - $t0 > 20) { break; }
        $tried++;
        $r = recovery_request_try($r);
        if ($r['status'] === 'found') { $found++; }
    }
    return $tried ? "Checked $tried open request(s), found $found." : 'No open requests to check.';
}

// ============================================================================
// SUBSCRIPTION RENEWAL REMINDERS
// ============================================================================

/**
 * Stage 1: 3 days before the end · stage 2: 1 day before · stage 3: the day after it ended.
 * Skipped when the subscriber already renewed (a later subscription of the same account/renewal chain), turned
 * reminders off, or has no e-mail address.
 */
function job_renewals(): string
{
    if (setting('renew_reminders', '1') !== '1' || setting('pass_enabled', '0') !== '1') { return 'Reminders are switched off.'; }
    $site = setting('site_name', 'PATADOCS'); $sent = 0;
    $rows = db_all("SELECT o.*, u.remind_renewal, u.email AS user_email, u.name AS user_name FROM orders o LEFT JOIN users u ON u.id = o.user_id
                    WHERE o.status = 'paid' AND o.pass_days IS NOT NULL AND o.amount > 0 AND o.remind_stage < 3
                    AND o.access_until BETWEEN (NOW() - INTERVAL 2 DAY) AND (NOW() + INTERVAL 3 DAY) LIMIT 200");
    foreach ($rows as $o) {
        $left = strtotime((string)$o['access_until']) - time();
        $stage = $left <= 0 ? 3 : ($left <= 86400 ? 2 : 1);
        if ($stage <= (int)$o['remind_stage']) { continue; }
        db_exec('UPDATE orders SET remind_stage = ? WHERE id = ?', [$stage, $o['id']]);
        if ($stage === 3 && $left < -2 * 86400) { continue; }
        // Already renewed? (a later paid subscription continuing this one, or of the same account ending later)
        $renewed = db_val("SELECT id FROM orders WHERE status = 'paid' AND pass_days IS NOT NULL AND id <> ? AND access_until > ? AND (renews_order_id = ? OR (user_id IS NOT NULL AND user_id = ?)) LIMIT 1",
            [$o['id'], $o['access_until'], $o['id'], (int)$o['user_id']]);
        if ($renewed) { continue; }
        if ($o['user_id'] && (int)$o['remind_renewal'] === 0) { continue; }
        $to = $o['email'] ?: $o['user_email'];
        if (!$to) { continue; }
        $plan = $o['plan_id'] ? plan_get((int)$o['plan_id']) : null;
        $renew = $plan && $plan['active'] ? url('payment.php?pass=' . $plan['id']) : page_url('premium');
        $when = $stage === 3 ? 'ended on ' . fmt_date($o['access_until']) : 'ends ' . ($stage === 2 ? 'tomorrow' : 'in 3 days') . ' (' . fmt_date($o['access_until'], true) . ')';
        send_mail((string)$to, $stage === 3 ? 'Your ' . $site . ' subscription has ended' : 'Your ' . $site . ' subscription ' . ($stage === 2 ? 'ends tomorrow' : 'ends in 3 days'), implode("\n", [
            'Hello' . (($o['customer_name'] ?: $o['user_name']) ? ' ' . ($o['customer_name'] ?: $o['user_name']) : '') . ',', '',
            'Your subscription "' . $o['item_title'] . '" ' . $when . '.', '',
            $plan ? 'Renew it in one tap (' . money($plan['price']) . ' for ' . plan_period($plan['days']) . '):' : 'See the plans:', $renew, '',
            'Renewing early never wastes a day — the new period starts when the current one ends.',
            'Nothing is ever charged automatically.', '',
            'Manage your subscription or turn these reminders off: ' . page_url('account'), '', $site]));
        $sent++;
    }
    return $sent ? "Sent $sent reminder(s)." : 'No reminders due.';
}
