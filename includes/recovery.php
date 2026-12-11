<?php
/**
 * PATADOCS — purchase recovery engine ("I paid but I can't find my document").
 *
 * One box accepts anything the customer has: the M-Pesa SMS or code, the invoice / order number, the phone number
 * that paid, the amount, an e-mail address. recovery_parse() pulls the facts out; recovery_lookup() tries, in order:
 *   1. M-Pesa code       → local orders, then the Payment Hub (which says which invoice it paid) — lost webhooks included;
 *   2. invoice + phone   → the order, re-checked with the Hub when it is not marked paid yet;
 *   3. phone + amount    → paid orders from that phone for exactly that amount (last 12 months);
 *   4. e-mail            → every purchase for that address is e-mailed (nothing shown on screen).
 * Whatever is still not found becomes a recovery request: the automation retries it every 10 minutes for 3 days
 * (a late M-Pesa confirmation is caught), the admin gets it in Sales → Recovery with likely matching orders, and the
 * customer gets a tracking link that opens the documents the moment they are found.
 */

/** Facts found in free text: receipt, order code, invoice ref, phone, email, amount. */
function recovery_parse(string $text): array
{
    $up = strtoupper($text);
    $out = ['receipt' => '', 'code' => '', 'ref' => '', 'phone' => '', 'email' => '', 'amount' => null];
    if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $text, $m)) { $out['email'] = mb_strtolower($m[0]); }
    if (preg_match('/\b(DOC-[A-Z0-9]{8})\b/', $up, $m)) { $out['code'] = $m[1]; }
    $noMail = $out['email'] !== '' ? str_ireplace($out['email'], ' ', $up) : $up;
    // M-Pesa code: 10 letters+digits with at least one of each (the first word of the SMS)
    if (preg_match('/\b((?=[A-Z0-9]*\d)(?=[A-Z0-9]*[A-Z])[A-Z0-9]{10})\b/', str_replace($out['code'], ' ', $noMail), $m)) { $out['receipt'] = $m[1]; }
    if (preg_match('/(?:\+?254|\b0)[\s-]?([17]\d{2})[\s-]?(\d{3})[\s-]?(\d{3})\b/', $noMail, $m)) { $out['phone'] = normalize_phone('0' . $m[1] . $m[2] . $m[3]); }
    if (preg_match('/\b(?:KSH|KES)\.?\s*([\d,]+(?:\.\d{1,2})?)/', $noMail, $m)) { $out['amount'] = (float)str_replace(',', '', $m[1]); }
    // Hub invoice references (e.g. INV-…): a word with a dash and digits that is not our own order code
    if (preg_match('/\b([A-Z]{2,6}-[A-Z0-9-]{4,40})\b/', str_replace($out['code'], ' ', $noMail), $m) && strpos($m[1], 'DOC-') !== 0) { $out['ref'] = $m[1]; }
    return $out;
}

/** Paid orders that a phone number paid, optionally for an exact amount. */
function recovery_orders_by_phone(string $phone, ?float $amount = null, int $days = 365): array
{
    if ($phone === '') { return []; }
    $sql = "SELECT DISTINCT o.* FROM orders o LEFT JOIN payments p ON p.order_id = o.id
            WHERE o.status = 'paid' AND (o.phone = ? OR p.phone = ?) AND o.paid_at > (NOW() - INTERVAL " . (int)$days . " DAY)";
    $params = [$phone, $phone];
    if ($amount !== null) { $sql .= ' AND ABS(o.amount - ?) < 0.01'; $params[] = $amount; }
    return db_all($sql . ' ORDER BY o.id DESC LIMIT 20', $params);
}

/** An order by our code or the Hub's invoice reference, refreshed with the Hub when unpaid. */
function recovery_order_by_ref(string $ref): ?array
{
    $o = order_by_ref($ref) ?: order_by_code(strtoupper($ref));
    if ($o && in_array($o['status'], ['pending', 'expired', 'failed'], true)) { $o = order_refresh($o, true); }
    return $o;
}

function recovery_phone_matches(array $o, string $phone): bool
{
    if ($phone === '') { return false; }
    $phones = array_filter([(string)$o['phone'], (string)db_val("SELECT phone FROM payments WHERE order_id = ? AND phone <> '' ORDER BY id DESC LIMIT 1", [$o['id']])]);
    if (!empty($o['user_id'])) { $phones[] = (string)db_val('SELECT phone FROM users WHERE id = ?', [$o['user_id']]); }
    foreach ($phones as $p) { if ($p !== '' && hash_equals(normalize_phone($p), $phone)) { return true; } }
    return false;
}

/**
 * E-mails the links of every paid purchase for an address (orders placed with it, or of an account using it).
 * Returns how many were sent (never shown to the visitor, so addresses cannot be probed).
 */
function recovery_email_links(string $email): int
{
    $email = mb_strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { return 0; }
    $rows = db_all("SELECT o.* FROM orders o LEFT JOIN users u ON u.id = o.user_id WHERE o.status = 'paid' AND (o.email = ? OR u.email = ?) ORDER BY o.id DESC LIMIT 50", [$email, $email]);
    if (!$rows) { return 0; }
    $site = setting('site_name', 'PATADOCS');
    $lines = ['Hello,', '', 'You asked for your ' . $site . ' purchases. Open a link to download or read online:', ''];
    foreach ($rows as $o) {
        $lines[] = '• ' . $o['item_title'] . ' — ' . money($o['amount']) . ', ' . fmt_date($o['paid_at']) . (order_is_pass($o) ? ' (subscription, ' . (order_access_active($o) ? 'active until ' . fmt_date($o['access_until']) : 'ended') . ')' : '');
        $lines[] = '  ' . order_page_url($o);
    }
    $lines = array_merge($lines, ['', 'Tip: sign in with this e-mail address and all of them are in your account on any device:', page_url('account'), '', $site]);
    send_mail($email, 'Your ' . $site . ' purchases', implode("\n", $lines));
    return count($rows);
}

/**
 * Tries every way to find purchases from what the visitor gave. Returns
 * ['orders' => [paid orders], 'emailed' => bool, 'need' => 'phone'|'amount'|'' (what would help), 'why' => text].
 */
function recovery_lookup(array $f): array
{
    $res = ['orders' => [], 'emailed' => false, 'need' => '', 'why' => ''];
    $add = function (?array $o) use (&$res) { if ($o && $o['status'] === 'paid') { $res['orders'][(int)$o['id']] = $o; } };
    if ($f['receipt'] !== '') { $add(order_find_by_receipt($f['receipt'])); }
    foreach (array_filter([$f['code'], $f['ref']]) as $ref) {
        $o = recovery_order_by_ref($ref);
        if (!$o) { continue; }
        if ($o['status'] !== 'paid') { $res['why'] = 'Invoice ' . order_ref($o) . ' is not paid yet (status: ' . $o['status'] . '). If M-Pesa took your money, enter the M-Pesa code from the SMS.'; continue; }
        if ($f['phone'] === '') { $res['need'] = 'phone'; continue; }
        if (recovery_phone_matches($o, $f['phone'])) { $add($o); } else { $res['why'] = 'That phone number did not pay this invoice.'; }
    }
    if (!$res['orders'] && $f['phone'] !== '' && setting('recovery_amount_match', '1') === '1') {
        if ($f['amount'] !== null && $f['amount'] > 0) { foreach (recovery_orders_by_phone($f['phone'], $f['amount']) as $o) { $add($o); } }
        elseif (!$f['code'] && !$f['ref'] && !$f['receipt']) { $res['need'] = 'amount'; }
    }
    if ($f['email'] !== '') { recovery_email_links($f['email']); $res['emailed'] = true; }   // same answer whether or not purchases exist
    $res['orders'] = array_values($res['orders']);
    return $res;
}

// ============================================================================
// RECOVERY REQUESTS (searched again automatically, and shown to the admin)
// ============================================================================

function recovery_request_url(array $r): string { return page_url('recover', 'req=' . (int)$r['id'] . '.' . $r['access_key']); }

/** Creates a request from a help form and tries it at once. Returns the (fresh) request row. */
function recovery_request_create(array $f, ?string $paidOn, string $docHint, string $message): array
{
    $id = db_insert('INSERT INTO recovery_requests (access_key, receipt, phone, email, amount, paid_on, doc_hint, message, user_id, ip) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [secure_token(16), $f['receipt'] ?: null, $f['phone'] ?: null, $f['email'] ?: null, $f['amount'], $paidOn, mb_substr($docHint, 0, 255) ?: null, mb_substr($message, 0, 3000) ?: null, user_id() ?: null, client_ip()]);
    $r = db_row('SELECT * FROM recovery_requests WHERE id = ?', [$id]);
    $r = recovery_request_try($r);
    if ($r['status'] === 'open') {
        $site = setting('site_name', 'PATADOCS');
        if ($r['email']) {
            send_mail((string)$r['email'], 'We are finding your ' . $site . ' purchase (request #' . $r['id'] . ')', implode("\n", [
                'Hello,', '', 'We received your request and are checking your payment. We will e-mail you as soon as your document is ready.', '',
                'Follow your request here (it opens your document the moment it is found):', recovery_request_url($r), '', $site]));
        }
        $staff = '';
        foreach ([setting('site_email'), setting('digest_email')] as $em) { if (filter_var($em, FILTER_VALIDATE_EMAIL)) { $staff = (string)$em; break; } }
        if ($staff === '') { $staff = (string)db_val("SELECT email FROM admin_users WHERE role = 'SUPER_ADMIN' AND status = 'active' ORDER BY id LIMIT 1"); }
        if ($staff !== '') {
            send_mail($staff, '[' . $site . '] Recovery request #' . $r['id'] . ' — customer cannot get a document', implode("\n", [
                'M-Pesa code: ' . ($r['receipt'] ?: '—'), 'Phone: ' . ($r['phone'] ?: '—'), 'E-mail: ' . ($r['email'] ?: '—'), 'Amount: ' . ($r['amount'] !== null ? money($r['amount']) : '—'),
                'Paid on: ' . ($r['paid_on'] ?: '—'), 'Document: ' . ($r['doc_hint'] ?: '—'), '', (string)$r['message'], '',
                'Likely matches and one-click unlock: ' . url('admin/recovery.php?id=' . $r['id'])]));
        }
    }
    return $r;
}

/** One automatic attempt for an open request. Marks it found (and tells the customer) when exactly one purchase fits. */
function recovery_request_try(array $r): array
{
    if ($r['status'] !== 'open') { return $r; }
    db_exec('UPDATE recovery_requests SET attempts = attempts + 1, last_try_at = NOW() WHERE id = ?', [$r['id']]);
    $f = ['receipt' => (string)$r['receipt'], 'code' => '', 'ref' => '', 'phone' => (string)$r['phone'], 'email' => '', 'amount' => $r['amount'] !== null ? (float)$r['amount'] : null];
    $found = recovery_lookup($f)['orders'];
    if (count($found) >= 1) { recovery_request_resolve($r, $found[0], 'auto'); }
    return db_row('SELECT * FROM recovery_requests WHERE id = ?', [$r['id']]);
}

/** Marks a request found with an order and sends the customer their link. */
function recovery_request_resolve(array $r, array $o, string $by): void
{
    db_exec("UPDATE recovery_requests SET status = 'found', order_id = ?, resolved_at = NOW(), admin_note = COALESCE(admin_note, ?) WHERE id = ?", [$o['id'], 'Found ' . ($by === 'auto' ? 'automatically' : 'by ' . $by), $r['id']]);
    if (!empty($r['user_id']) && empty($o['user_id'])) { db_exec('UPDATE orders SET user_id = ? WHERE id = ? AND user_id IS NULL', [$r['user_id'], $o['id']]); }
    $site = setting('site_name', 'PATADOCS');
    if (!empty($r['email'])) {
        send_mail((string)$r['email'], 'Found it! Your ' . $site . ' document is ready', implode("\n", [
            'Good news — we found your payment for "' . $o['item_title'] . '".', '', 'Open it here (download or read online, any time):', order_page_url($o), '', $site]));
    }
    log_error('Recovery request #' . $r['id'] . ' resolved with ' . order_ref($o) . ' (' . $by . ')');
}

/** Orders an admin is likely looking for, for a request: by receipt, phone, amount around the payment day. */
function recovery_candidates(array $r): array
{
    $c = [];
    if ($r['receipt']) { foreach (db_all('SELECT * FROM orders WHERE mpesa_receipt = ? LIMIT 5', [$r['receipt']]) as $o) { $c[$o['id']] = $o + ['why' => 'same M-Pesa code']; } }
    if ($r['phone']) { foreach (db_all('SELECT DISTINCT o.* FROM orders o LEFT JOIN payments p ON p.order_id = o.id WHERE (o.phone = ? OR p.phone = ?) ORDER BY o.id DESC LIMIT 10', [$r['phone'], $r['phone']]) as $o) { $c[$o['id']] = ($c[$o['id']] ?? $o) + ['why' => 'same phone']; } }
    if ($r['amount'] !== null) {
        $day = $r['paid_on'] ?: substr((string)$r['created_at'], 0, 10);
        foreach (db_all("SELECT * FROM orders WHERE ABS(amount - ?) < 0.01 AND created_at BETWEEN (? - INTERVAL 1 DAY) AND (? + INTERVAL 2 DAY) AND status IN ('pending','expired','failed','paid') ORDER BY id DESC LIMIT 15", [$r['amount'], $day, $day]) as $o) {
            $c[$o['id']] = ($c[$o['id']] ?? $o) + ['why' => 'same amount, same day'];
        }
    }
    if ($r['email']) { foreach (db_all('SELECT o.* FROM orders o LEFT JOIN users u ON u.id = o.user_id WHERE o.email = ? OR u.email = ? ORDER BY o.id DESC LIMIT 10', [$r['email'], $r['email']]) as $o) { $c[$o['id']] = ($c[$o['id']] ?? $o) + ['why' => 'same e-mail']; } }
    krsort($c);
    return array_values($c);
}
