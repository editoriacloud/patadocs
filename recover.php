<?php
/**
 * PATADOCS — Recover a purchase (no customer accounts).
 * Ownership is proven with the M-Pesa transaction code (from the M-Pesa SMS) — looked up locally and, when this site never
 * received it (a lost webhook, a closed tab), at the Payment Hub, which says which invoice it paid — OR with the invoice
 * reference + the phone number that paid. A recovered purchase is added to My Library on this device.
 * Guessing reveals nothing; attempts are rate limited.
 */
require __DIR__ . '/includes/init.php';

$error = ''; $mode = 'receipt';
if (is_post()) {
    csrf_check();
    $mode = post_str('mode', 10) === 'order' ? 'order' : 'receipt';
    if (!rate_limit('recover:' . client_ip(), 12, 3600)) { $error = 'Too many attempts. Please try again in an hour, or contact us with your M-Pesa code.'; }
    else {
        $order = null;
        if ($mode === 'receipt') {
            $rc = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', post_str('receipt', 40)));
            // People paste the whole M-Pesa SMS: take the code at its start ("SGH7X1YZ2A Confirmed. Ksh50.00 sent to…")
            if (preg_match('/\b((?=[A-Z0-9]*\d)(?=[A-Z0-9]*[A-Z])[A-Z0-9]{10})\b/', strtoupper(post_str('receipt', 400)), $m)) { $rc = $m[1]; }
            if (strlen($rc) >= 8) { $order = order_find_by_receipt($rc); }
            if (!$order) { $error = 'We could not find a confirmed payment with that M-Pesa code yet. Check the code in your M-Pesa SMS (10 letters and numbers, e.g. SGH7X1YZ2A). If you paid in the last few minutes, wait a minute and try again.'; }
        } else {
            $ref = trim(post_str('order', 100));                  // the Hub invoice reference (older receipts: DOC-… codes)
            $o = order_by_ref($ref) ?: order_by_code(strtoupper($ref));
            $phone = normalize_phone(post_str('phone', 20));
            if ($o && $o['status'] !== 'paid' && in_array($o['status'], ['pending', 'expired', 'failed'], true)) { $o = order_refresh($o, true); }
            if ($o && $phone !== '' && $o['status'] === 'paid') {
                $phones = array_filter([(string)$o['phone'], (string)db_val("SELECT phone FROM payments WHERE order_id = ? AND phone <> '' ORDER BY id DESC LIMIT 1", [$o['id']])]);
                foreach ($phones as $p) { if (hash_equals(normalize_phone($p), $phone)) { $order = $o; break; } }
            }
            if (!$order) { $error = 'We could not verify that purchase with this invoice and phone number. Try your M-Pesa code instead — it is the easiest way.'; }
        }
        if ($order) {
            library_add($order);
            log_error('Purchase recovered: ' . order_ref($order) . ' via ' . $mode . ' from ' . client_ip());
            redirect(order_page_url($order), 303);
        }
    }
}
$meta = ['title' => 'Recover Purchase', 'nav' => '', 'robots' => 'noindex,nofollow', 'canonical' => page_url('recover'), 'description' => 'Recover your purchased document with your M-Pesa code — no account needed.'];
include __DIR__ . '/includes/header.php';
?>
<section class="page-section active" id="page-recover">
    <div class="panel">
        <div class="panel-header orange">RECOVER PURCHASE</div>
        <div class="panel-body">
            <?php if ($error) { echo '<div class="alert alert-error">' . e($error) . '</div>'; } ?>
            <p class="desc-text" style="margin-bottom:14px;">Paid but can’t find your document, changed phone, or the download didn’t work? Enter the <strong>M-Pesa code</strong> from your payment SMS and your purchase opens right away — download it or read it online, as many times as you need. No account needed.</p>
            <form class="pd-form" method="post" style="max-width:680px;">
                <?= csrf_field() ?>
                <div class="tabs" data-scope="#recoverTabs" style="margin-bottom:0;">
                    <button type="button" class="tab<?= $mode === 'receipt' ? ' active' : '' ?>" data-tab="rec-receipt" onclick="document.getElementById('recMode').value='receipt'">M-Pesa code (easiest)</button>
                    <button type="button" class="tab<?= $mode === 'order' ? ' active' : '' ?>" data-tab="rec-order" onclick="document.getElementById('recMode').value='order'">Invoice + phone</button>
                </div>
                <input type="hidden" name="mode" id="recMode" value="<?= e($mode) ?>">
                <div id="recoverTabs">
                    <div class="tab-pane<?= $mode === 'receipt' ? ' active' : '' ?>" id="rec-receipt">
                        <div class="frow"><label for="rReceipt">M-Pesa transaction code</label><input type="text" id="rReceipt" name="receipt" maxlength="400" placeholder="e.g. SGH7X1YZ2A — or paste the whole M-Pesa SMS" style="text-transform:uppercase;" autocomplete="off"><span class="help">It is the first word of the M-Pesa confirmation SMS.</span></div>
                    </div>
                    <div class="tab-pane<?= $mode === 'order' ? ' active' : '' ?>" id="rec-order">
                        <div class="form-grid">
                            <div class="frow"><label for="rOrder">Invoice reference</label><input type="text" id="rOrder" name="order" maxlength="100" placeholder="as shown on your payment page / receipt"></div>
                            <div class="frow"><label for="rPhone">Phone used to pay</label><input type="tel" id="rPhone" name="phone" maxlength="20" placeholder="07XX XXX XXX"></div>
                        </div>
                    </div>
                </div>
                <div class="form-actions"><button type="submit" class="btn-classic primary">🔎 FIND MY DOCUMENT</button><a class="btn-classic" href="<?= e(page_url('library')) ?>">📚 MY LIBRARY</a></div>
            </form>
            <div class="section-title" style="margin-top:22px;">STILL STUCK?</div>
            <ul class="help-list">
                <li>M-Pesa money left your account but the page kept waiting? It is safe — the confirmation usually arrives within a few minutes. Enter your M-Pesa code above.</li>
                <li>Download starts but the file won’t open on your phone? Use <strong>📖 Read online</strong> on your purchase page, or install a PDF / Word reader app.</li>
                <li>Inside Facebook, WhatsApp or TikTok? Open the page in Chrome or Safari — those apps often block downloads.</li>
                <li>Nothing works? <a href="<?= e(page_url('contact')) ?>">Contact us</a> with your M-Pesa code — a person will send your document. You never pay twice.</li>
            </ul>
        </div>
    </div>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
