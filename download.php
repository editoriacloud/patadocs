<?php
/**
 * PATADOCS — file delivery. The original file is NEVER linked directly.
 *   A) POST action=free          → a free document (CSRF): short-lived token, then ?token=…
 *   B) ?o=ORDER&k=KEY&d=DOC      → a paid purchase or pass (see includes/library.php): checked against the order on every
 *                                  request, resumable (HTTP Range), fair-use limited per day — never "used up" by clicks.
 *      &inline=1                 → shown in the browser (the built-in reader) instead of saved.
 *   C) ?token=…                  → older links. A paid token is just proof of its order, so a link from an old receipt
 *                                  keeps working for as long as the purchase does. Free tokens: time + use limited.
 */
require __DIR__ . '/includes/init.php';

$back = [['📚 MY LIBRARY', page_url('library')], ['🧾 RECOVER PURCHASE', page_url('recover')], ['🔍 SEARCH DOCUMENTS', page_url('search')]];
$counted = ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD' && !request_is_continuation();

// ---- A) Free download request → create token → redirect ---------------------------------
if (is_post() && post_str('action', 10) === 'free') {
    csrf_check();
    if (!rate_limit('free:' . client_ip(), 40, 3600)) { abort_page(429, 'Slow down', 'Too many downloads from your connection. Please try again in a little while.', $back); }
    $mins = max(1, (int)setting('free_token_minutes', 30)); $max = max(1, (int)setting('free_token_max', 3));

    if (post_int('col') > 0) {                                   // free bundle → one link per document
        $col = db_row("SELECT * FROM collections WHERE id = ? AND status = 'published'", [post_int('col')]);
        if (!$col || !((int)$col['is_free'] === 1 || (float)$col['price'] <= 0)) { abort_page(403, 'Not a free bundle', 'This bundle is not free.', $back); }
        $docs = db_all("SELECT d.* FROM collection_documents cd JOIN documents d ON d.id = cd.document_id WHERE cd.collection_id = ? AND d.status = 'published' AND d.file_name IS NOT NULL ORDER BY cd.sort_order, d.title LIMIT 60", [$col['id']]);
        $links = [];
        foreach ($docs as $d) { $t = token_create((int)$d['id'], null, 'free', $mins, $max); $links[] = ['title' => $d['title'], 'format' => doc_ext_label($d['file_ext']), 'url' => download_url($t['token'])]; }
        $meta = ['title' => 'Your downloads', 'robots' => 'noindex,nofollow', 'nav' => ''];
        include __DIR__ . '/includes/header.php';
        echo '<section class="page-section active"><div class="panel"><div class="panel-header green">⬇ ' . e(strtoupper($col['title'])) . '</div><div class="panel-body">';
        echo in_app_notice_html(collection_url($col));
        echo '<p class="help" style="margin-bottom:12px;">Click each document to download it. These links expire in ' . (int)$mins . ' minutes — you can always come back to the bundle page for new ones.</p>';
        foreach ($links as $l) { echo '<div class="result-area" style="margin-bottom:8px;"><div class="result-row"><strong>' . e($l['title']) . '</strong> <span class="muted">' . e($l['format']) . '</span><a class="btn-classic success btn-sm" style="margin-left:auto;" href="' . e($l['url']) . '">⬇ DOWNLOAD</a></div></div>'; }
        echo '</div></div></section>';
        include __DIR__ . '/includes/footer.php'; exit;
    }

    $doc = doc_get(post_int('doc'));
    if (!$doc || $doc['status'] !== 'published' || empty($doc['file_name'])) { abort_page(404, 'Document not found', 'This document is not available.', $back); }
    if (!((int)$doc['is_free'] === 1 || (float)$doc['price'] <= 0)) { abort_page(403, 'Paid document', 'This document is not free. Please use the Buy & Download button.', [['↩ BACK TO DOCUMENT', doc_url($doc)]]); }
    $t = token_create((int)$doc['id'], null, 'free', $mins, $max);
    redirect(download_url($t['token']), 303);
}

/** Delivers a document under a paid order (purchase or pass). */
function deliver_paid(array $o, array $doc, bool $inline, bool $counted, array $back): void
{
    if ($counted) {
        $why = access_fair_use($o, (int)$doc['id']);
        if ($why !== '') { abort_page(429, 'Please try again later', $why, $back); }
    }
    if ($inline) {
        $src = reader_source($doc);
        if (!$src) { abort_page(415, 'Cannot show this file online', 'This file type cannot be opened in the reader. Please use Download instead.', [['⬇ DOWNLOAD', access_url($o, (int)$doc['id'])]]); }
        if ($counted) { access_log($o, $doc, 'file'); }
        deliver_file($src[0], $src[2], $src[1], true);
    }
    if ($counted) { access_log($o, $doc, 'download'); }
    deliver_file(doc_private_path($doc), doc_download_name($doc), doc_mime((string)$doc['file_ext']), false);
}

/** A friendly dead-end that always offers a way forward. */
function access_fail(string $reason, ?array $o, array $back): void
{
    $msgs = [
        'invalid'     => ['Link not recognised', 'This link is incomplete or was mistyped. Open the purchase from “My Library” on the phone you paid with, or recover it with your M-Pesa code.'],
        'unpaid'      => ['Payment not confirmed yet', 'We have not received confirmation of this payment from M-Pesa yet. If you paid, it usually arrives within a minute — open the payment page to check again, or recover it with your M-Pesa code.'],
        'ended'       => ['Access period ended', 'The access period for this purchase has ended.'],
        'not_covered' => ['Not part of this purchase', 'This document is not included in this purchase.'],
        'unavailable' => ['File temporarily unavailable', 'Your purchase is safe, but this file is temporarily unavailable on our side. Our team has been alerted. Please try again later or contact us — you will not need to pay again.'],
        'refunded'    => ['Order refunded', 'This order was refunded, so the document is no longer available.'],
    ];
    [$t, $m] = $msgs[$reason] ?? $msgs['invalid'];
    $links = $back;
    if ($o && $reason === 'unpaid') { array_unshift($links, ['🔄 CHECK PAYMENT', url('payment.php?' . order_qs($o))]); }
    if ($reason === 'unavailable') { array_unshift($links, ['✉ CONTACT US', page_url('contact')]); }
    abort_page($reason === 'unavailable' ? 503 : ($reason === 'refunded' ? 403 : 404), $t, $m, $links);
}

// ---- B) Paid purchase / pass ------------------------------------------------------------
if (get_str('o', 20) !== '' && get_str('k', 40) !== '') {
    $chk = access_check(get_str('o', 20), get_str('k', 40), get_int('d'));
    if (!$chk['ok']) { access_fail($chk['reason'], $chk['order'] ?? null, $back); }
    library_add($chk['order']);
    deliver_paid($chk['order'], $chk['doc'], get_int('inline') === 1, $counted, $back);
}

// ---- C) Token links ---------------------------------------------------------------------
$token = get_str('token', 64);
if (preg_match('/^[a-f0-9]{64}$/', $token) && ($t = db_row('SELECT * FROM download_tokens WHERE token = ?', [$token])) && $t['type'] === 'paid' && $t['order_id']) {
    $o = order_get((int)$t['order_id']);
    if ($o && $t['status'] !== 'revoked') {
        $chk = access_check((string)$o['order_code'], (string)$o['access_key'], (int)$t['document_id']);
        if (!$chk['ok']) { access_fail($chk['reason'], $o, $back); }
        library_add($o);
        deliver_paid($chk['order'], $chk['doc'], false, $counted, $back);
    }
}
$chk = token_check($token);
if (!$chk['ok']) {
    [$title, $msg] = download_fail_message($chk['reason']);
    abort_page(in_array($chk['reason'], ['expired', 'exhausted', 'revoked'], true) ? 410 : ($chk['reason'] === 'refunded' ? 403 : 404), $title, $msg, $back);
}
$t = $chk['token']; $doc = $chk['doc'];
// A resumed download, a HEAD check or the second request of Android's download manager is not another download
$repeat = $t['last_download_at'] && time() - strtotime((string)$t['last_download_at']) < 120;
if ($counted && !$repeat) {
    if (!token_consume((int)$t['id'])) { abort_page(410, 'Download limit reached', 'This link has just reached its download limit. Go back to the document page for a new free link.', array_merge([['↩ BACK TO DOCUMENT', doc_url($doc)]], $back)); }
    db_insert('INSERT INTO download_logs (token_id, document_id, order_id, type, ip, user_agent) VALUES (?, ?, ?, ?, ?, ?)',
        [$t['id'], $doc['id'], $t['order_id'], $t['type'], client_ip(), mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255)]);
    db_exec('UPDATE documents SET ' . ($t['type'] === 'paid' ? 'paid_downloads = paid_downloads + 1' : 'free_downloads = free_downloads + 1') . ', updated_at = updated_at WHERE id = ?', [$doc['id']]);
}
deliver_file(doc_private_path($doc), doc_download_name($doc), doc_mime((string)$doc['file_ext']), false);
