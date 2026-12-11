<?php
/**
 * PATADOCS — Recover a purchase: one smart box (M-Pesa SMS / code, invoice, phone, e-mail), a second step when one
 * more fact is needed, and a help request that keeps searching automatically and lets the customer follow it.
 * Logic: includes/recovery.php. Recovered purchases are added to My Library (and to the account when signed in).
 */
require __DIR__ . '/includes/init.php';

$error = ''; $notice = ''; $need = ''; $f = ['receipt' => '', 'code' => '', 'ref' => '', 'phone' => '', 'email' => '', 'amount' => null];
$q = ''; $showHelp = false; $req = null;

// ---- Following a help request -------------------------------------------------------------------------------
if (preg_match('/^(\d+)\.([a-f0-9]{32})$/', get_str('req', 60), $m)) {
    $req = db_row('SELECT * FROM recovery_requests WHERE id = ?', [(int)$m[1]]);
    if (!$req || !hash_equals((string)$req['access_key'], $m[2])) { $req = null; $error = 'This request link is not valid.'; }
    elseif ($req['status'] === 'open' && (!$req['last_try_at'] || time() - strtotime((string)$req['last_try_at']) > 60)) { $req = recovery_request_try($req); }
    if ($req && $req['status'] === 'found' && ($o = order_get((int)$req['order_id'])) && $o['status'] === 'paid') { library_add($o); redirect(order_page_url($o), 303); }
}

if (is_post()) {
    csrf_check();
    $act = post_str('action', 10) ?: 'find';
    if (!rate_limit('recover:' . client_ip(), 15, 3600)) { $error = 'Too many attempts from this network. Please try again in an hour — or send us a help request below and we will find it for you.'; $showHelp = true; }
    elseif ($act === 'help') {
        $f = recovery_parse(post_str('receipt', 400) . ' ' . post_str('email', 190));
        $f['phone'] = normalize_phone(post_str('phone', 20)) ?: $f['phone'];
        $amt = (float)str_replace(',', '', post_str('amount', 12)); $f['amount'] = $amt > 0 ? $amt : $f['amount'];
        $day = post_str('paid_on', 10); $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) ? $day : null;
        if ($f['receipt'] === '' && $f['phone'] === '' && $f['email'] === '') { $error = 'Please give at least your M-Pesa code, the phone number that paid, or your e-mail, so we can find your payment.'; $showHelp = true; }
        else {
            $r = recovery_request_create($f, $day, post_str('doc', 255), post_str('message', 3000));
            redirect(recovery_request_url($r), 303);
        }
    } else {
        // Smart box (+ the optional fields of the second step); older forms posted receipt / order / phone
        $q = trim(post_str('q', 600) . ' ' . post_str('receipt', 400) . ' ' . post_str('order', 100));
        $f = recovery_parse($q);
        if (($p = normalize_phone(post_str('phone', 20))) !== '') { $f['phone'] = $p; }
        $amt = (float)str_replace(',', '', post_str('amount', 12)); if ($amt > 0) { $f['amount'] = $amt; }
        if (!array_filter([$f['receipt'], $f['code'], $f['ref'], $f['phone'], $f['email']])) {
            $error = 'We could not read an M-Pesa code, invoice number, phone number or e-mail in that. The M-Pesa code is the first word of your M-Pesa SMS (10 letters and numbers, e.g. SGH7X1YZ2A).';
        } else {
            $res = recovery_lookup($f);
            if ($res['orders']) {
                foreach ($res['orders'] as $o) { library_add($o); }
                log_error('Purchase recovered: ' . implode(', ', array_map('order_ref', $res['orders'])) . ' from ' . client_ip());
                if (count($res['orders']) === 1) { redirect(order_page_url($res['orders'][0]), 303); }
                flash('success', 'Found ' . count($res['orders']) . ' purchases — they are all in your library now.');
                redirect(page_url('library'), 303);
            }
            $need = $res['need'];
            if ($res['emailed']) { $notice = 'If we have purchases for ' . $f['email'] . ', we have just e-mailed their links. Check your inbox (and Spam). ' . (accounts_enabled() ? 'You can also sign in with that address to see everything.' : ''); }
            if ($need === 'phone') { $notice = 'We found that invoice. To protect your purchase, enter the phone number that paid for it.'; }
            elseif ($need === 'amount') { $notice = 'Now enter the amount you paid from ' . '0' . substr($f['phone'], 3) . ' (it is in your M-Pesa SMS, e.g. Ksh50.00).'; }
            elseif (!$res['emailed']) {
                $error = $res['why'] ?: ($f['receipt'] !== '' ? 'We could not find a confirmed payment with M-Pesa code ' . $f['receipt'] . ' yet. If you paid in the last few minutes, wait one minute and try again. Otherwise send the help request below — we keep checking automatically and e-mail you.'
                    : 'We could not find a paid purchase with those details. Try the M-Pesa code from your SMS, or send the help request below.');
                $showHelp = true;
            }
        }
    }
}

$device = array_values(array_filter(library_orders(), function ($o) { return $o['status'] === 'paid'; }));
$meta = ['title' => 'Recover Purchase', 'nav' => '', 'robots' => 'noindex,nofollow', 'canonical' => page_url('recover'), 'description' => 'Get your purchased document back with your M-Pesa code, phone number or e-mail — no account needed.'];
include __DIR__ . '/includes/header.php';
$dPhone = $f['phone'] ? '0' . substr($f['phone'], 3) : '';
?>
<section class="page-section active" id="page-recover">
    <div class="panel">
        <div class="panel-header orange">🛟 GET MY DOCUMENT BACK</div>
        <div class="panel-body">
        <?php if ($req) { ?>
            <div class="sub-card">
                <div class="sub-top"><div><div class="sub-name">Help request #<?= (int)$req['id'] ?></div><div class="muted small">Sent <?= e(fmt_date($req['created_at'], true)) ?></div></div>
                    <?= $req['status'] === 'open' ? '<span class="badge b-orange">SEARCHING</span>' : '<span class="badge">' . e(strtoupper($req['status'])) . '</span>' ?></div>
                <?php if ($req['status'] === 'open') { ?>
                    <p class="desc-text">⏳ We are looking for your payment. We check again automatically every few minutes<?= $req['email'] ? ' and e-mail <strong>' . e($req['email']) . '</strong> the moment it is found' : '' ?>. A person also reviews every request.</p>
                    <p class="help">Keep this page: <strong>open it again any time</strong> — when your payment is found it opens your document straight away. Last check: <?= e($req['last_try_at'] ? time_ago($req['last_try_at']) : 'just now') ?>.</p>
                    <div class="form-actions"><a class="btn-classic primary" href="<?= e(recovery_request_url($req)) ?>">🔄 CHECK AGAIN NOW</a><button type="button" class="btn-classic" data-copy="<?= e(recovery_request_url($req)) ?>">📋 COPY THIS LINK</button></div>
                <?php } else { ?>
                    <p class="desc-text">This request is closed<?= $req['admin_note'] ? ': ' . e($req['admin_note']) : '' ?>. Need more help? <a href="<?= e(page_url('contact')) ?>">Contact us</a>.</p>
                <?php } ?>
            </div>
        <?php } ?>

            <?php if ($error) { echo '<div class="alert alert-error">' . e($error) . '</div>'; } ?>
            <?php if ($notice) { echo '<div class="alert alert-success">' . e($notice) . '</div>'; } ?>
            <?php if (!$req) { ?><p class="desc-text" style="margin-bottom:14px;">Paid but can’t find your document, changed phone, or the download didn’t work? <strong>Paste your M-Pesa SMS</strong> — or type your M-Pesa code, invoice number, the phone number that paid, or your e-mail. Your purchase opens right away. You never pay twice.</p><?php } ?>

            <form class="pd-form recover-box" method="post" style="max-width:720px;">
                <?= csrf_field() ?><input type="hidden" name="action" value="find">
                <div class="frow"><label for="rQ">M-Pesa SMS, M-Pesa code, invoice, phone or e-mail</label>
                    <textarea id="rQ" name="q" rows="3" maxlength="600" placeholder="e.g. SGH7X1YZ2A Confirmed. Ksh50.00 sent to EDITORIA … — or just SGH7X1YZ2A, or 0712 345 678, or you@example.com" autocomplete="off"><?= e($q) ?></textarea>
                    <span class="help">Easiest: long-press the M-Pesa SMS → Copy → paste it here.</span></div>
                <?php if ($need === 'phone' || $need === 'amount') { ?>
                    <div class="form-grid recover-step">
                        <div class="frow"><label for="rPhone">Phone number that paid</label><input type="tel" id="rPhone" name="phone" maxlength="20" value="<?= e($dPhone) ?>" placeholder="07XX XXX XXX" <?= $need === 'phone' ? 'autofocus required' : '' ?>></div>
                        <div class="frow"><label for="rAmt">Amount paid (KSh)</label><input type="text" inputmode="decimal" id="rAmt" name="amount" maxlength="12" value="<?= $f['amount'] ? e((string)$f['amount']) : '' ?>" placeholder="e.g. 50" <?= $need === 'amount' ? 'autofocus required' : '' ?>></div>
                    </div>
                <?php } ?>
                <div class="form-actions"><button type="submit" class="btn-classic primary">🔎 FIND MY DOCUMENT</button>
                    <?php if (accounts_enabled()) { echo user_current() ? '<a class="btn-classic" href="' . e(page_url('account')) . '">👤 MY ACCOUNT</a>' : '<a class="btn-classic" href="' . e(page_url('account', 'next=' . rawurlencode(parse_url(page_url('library'), PHP_URL_PATH) ?: ''))) . '">👤 SIGN IN</a>'; } ?></div>
            </form>

            <?php if ($device) { ?>
                <div class="alert alert-info" style="margin-top:12px;">📚 This device already has <strong><?= count($device) ?> purchase<?= count($device) > 1 ? 's' : '' ?></strong>. <a href="<?= e(page_url('library')) ?>">Open My Library</a>.</div>
            <?php } ?>

            <div class="section-title" style="margin-top:22px;">OTHER WAYS TO GET IT BACK</div>
            <div class="recover-ways">
                <div><strong>🧾 M-Pesa code</strong><p>The first word of the M-Pesa SMS. Works even if the payment page closed or the confirmation never reached us.</p></div>
                <div><strong>📱 Phone + amount</strong><p>Type the phone number that paid; we then ask the amount in the SMS.</p></div>
                <div><strong>📧 E-mail</strong><p>If you gave an e-mail when buying, type it: we send all your purchase links there.</p></div>
                <?php if (accounts_enabled()) { ?><div><strong>👤 Sign in</strong><p>With an account, every purchase is on every device. <a href="<?= e(page_url('account')) ?>">Sign in or create one</a>.</p></div><?php } ?>
            </div>

            <details class="help-request"<?= $showHelp ? ' open' : '' ?>>
                <summary>🙋 Still can’t find it? Send a help request — we keep searching for you</summary>
                <form class="pd-form" method="post" style="max-width:720px;"><?= csrf_field() ?><input type="hidden" name="action" value="help">
                    <p class="help">We check your payment automatically every few minutes for 3 days, and a person reviews every request. You get a link to follow it, and an e-mail when it is found.</p>
                    <div class="form-grid">
                        <div class="frow"><label for="hR">M-Pesa code or SMS</label><input type="text" id="hR" name="receipt" maxlength="400" value="<?= e($f['receipt']) ?>" style="text-transform:uppercase;"></div>
                        <div class="frow"><label for="hP">Phone that paid</label><input type="tel" id="hP" name="phone" maxlength="20" value="<?= e($dPhone) ?>"></div>
                        <div class="frow"><label for="hE">Your e-mail (to tell you)</label><input type="email" id="hE" name="email" maxlength="190" value="<?= e($f['email'] ?: (user_current()['email'] ?? '')) ?>"></div>
                        <div class="frow"><label for="hA">Amount paid (KSh)</label><input type="text" inputmode="decimal" id="hA" name="amount" maxlength="12" value="<?= $f['amount'] ? e((string)$f['amount']) : '' ?>"></div>
                        <div class="frow"><label for="hD">Date you paid</label><input type="date" id="hD" name="paid_on" max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>"></div>
                        <div class="frow"><label for="hDoc">Which document?</label><input type="text" id="hDoc" name="doc" maxlength="255" placeholder="title or link"></div>
                    </div>
                    <div class="frow"><label for="hM">What happened? <span class="muted">(optional)</span></label><textarea id="hM" name="message" rows="3" maxlength="3000"></textarea></div>
                    <div class="form-actions"><button type="submit" class="btn-classic success">📨 SEND HELP REQUEST</button></div>
                </form>
            </details>

            <div class="section-title" style="margin-top:22px;">QUICK FIXES</div>
            <ul class="help-list">
                <li>M-Pesa money left your account but the page kept waiting? It is safe — paste your M-Pesa SMS above.</li>
                <li>The file won’t open on your phone? Use <strong>📖 Read online</strong> on your purchase page, or install a PDF / Word reader app.</li>
                <li>Inside Facebook, WhatsApp or TikTok? Open the page in Chrome or Safari — those apps often block downloads.</li>
            </ul>
        </div>
    </div>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
