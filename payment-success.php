<?php
/**
 * PATADOCS — the buyer's order page ("Payment successful"). Verified server-side with the Payment Hub, then shows every
 * document of the order with DOWNLOAD and READ ONLINE. These buttons are checked against the order each time (they do
 * not run out after a few clicks), and the order is remembered on this device (My Library). Receipts link here.
 */
require __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/reviews.php';

$order = order_from_request($_GET);
if (!$order) { abort_page(404, 'Order not found', 'We could not find that order. If you already paid, recover it with your M-Pesa code.', [['🧾 RECOVER PURCHASE', page_url('recover')], ['📚 MY LIBRARY', page_url('library')], ['🏠 HOME', url('')]]); }
$receipt = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', get_str('r', 20)));   // M-Pesa receipt from the widget's onSuccess — a hint only
if ($receipt !== '' && $order['status'] !== 'paid') { order_confirm_receipt($order, $receipt); $order = order_get((int)$order['id']); }
$order = order_refresh($order, true);                             // never trust the browser: ask the Hub (invoice + payment status) now
if ($order['status'] !== 'paid') { redirect(url('payment.php?' . order_qs($order) . ($receipt !== '' ? '&r=' . rawurlencode($receipt) : ''))); }
library_add($order);
$isPass = order_is_pass($order);
$active = order_access_active($order);
$links = order_download_links($order);
$toReview = $isPass ? [] : review_pending_docs($order);
$fresh = (int)db_val('SELECT COUNT(*) FROM download_logs WHERE order_id = ?', [$order['id']]) === 0;
$pageUrl = order_page_url($order);
$auto = count($links) === 1 && $links[0]['fresh'] && $links[0]['available'] && in_app_browser() === '';
$meta = ['title' => $isPass ? 'Your pass is active' : 'Your purchase', 'robots' => 'noindex,nofollow', 'nav' => ''];
include __DIR__ . '/includes/header.php';
?>
<section class="page-section active" id="page-paid">
    <div class="panel"><div class="panel-header green">✅ <?= $fresh ? 'PAYMENT SUCCESSFUL' : 'YOUR PURCHASE' ?></div>
    <div class="panel-body" style="max-width:760px; margin:0 auto;">
        <div style="text-align:center;">
            <div style="font-size:3.4rem; color:#005a00; margin-bottom:6px;" aria-hidden="true">✓</div>
            <div style="font-size:1.5rem; font-weight:bold; font-family:Tahoma, sans-serif; margin-bottom:6px;"><?= $fresh ? 'Payment received — thank you!' : 'Welcome back!' ?></div>
            <div style="color:var(--text-secondary); margin-bottom:14px;"><?= $isPass ? e(pass_label($order)) : 'Your document' . (count($links) > 1 ? 's are' : ' is') . ' ready. This page is saved in <strong>My Library</strong> on this device.' ?></div>
        </div>
        <?= in_app_notice_html($pageUrl) ?>
        <?php if ($isPass) { ?>
            <div class="alert alert-success">🎟️ <strong>Subscription active.</strong> Open any premium document and press <strong>“Download with my subscription”</strong> — up to <?= order_docs_per_day($order) ?> different documents a day until <?= e(fmt_date($order['access_until'], true)) ?>.</div>
            <div class="form-actions" style="justify-content:center;"><a class="btn-classic primary" href="<?= e(page_url('search')) ?>">🔍 BROWSE DOCUMENTS</a><a class="btn-classic" href="<?= e(page_url('library')) ?>">📚 MY LIBRARY</a></div>
        <?php } ?>
        <?php foreach ($links as $l) { ?>
            <div class="doc-selected owned-doc">
                <div class="name" style="color:var(--text-primary);"><?= e($l['title']) ?></div><div class="doc-facts"><span><?= e($l['format']) ?></span></div>
                <?php if (!$l['available']) { ?>
                    <div class="alert alert-warn">This file is temporarily unavailable on our side — your purchase is safe. Our team has been alerted; please try again later or <a href="<?= e(page_url('contact')) ?>">contact us</a>.</div>
                <?php } else { ?>
                <div class="owned-actions">
                    <a class="btn-classic success" href="<?= e($l['url']) ?>" <?= $auto ? 'data-autodownload' : '' ?>><span style="font-size:1.05rem;">⬇ DOWNLOAD</span></a>
                    <?php if ($l['read']) { ?><a class="btn-classic primary" href="<?= e($l['read']) ?>"><span style="font-size:1.05rem;">📖 READ ONLINE</span></a><?php } ?>
                </div>
                <?php } ?>
            </div>
        <?php } ?>
        <?php if (!$isPass && !$links) { echo '<div class="alert alert-warn">' . ($active ? 'The documents of this order are no longer available. Please <a href="' . e(page_url('contact')) . '">contact us</a> with invoice <strong>' . e(order_ref($order)) . '</strong>.' : 'The access period of this purchase has ended.') . '</div>'; } ?>
        <?php if ($links) { ?>
            <div class="help" style="text-align:center;"><?= $auto ? 'Your download starts automatically. ' : '' ?>Download as often as you need — <strong>the buttons keep working</strong><?= $order['access_until'] ? ' until ' . e(fmt_date($order['access_until'])) : '' ?>. Download did not start or will not open? Use <strong>Read online</strong>.</div>
        <?php } ?>
        <div class="result-area" style="margin-top:16px;">
            <div class="result-row"><strong>Invoice:</strong> <span class="mono"><?= e(order_ref($order)) ?></span></div>
            <?php if ($order['mpesa_receipt']) { echo '<div class="result-row"><strong>M-Pesa code:</strong> <span class="mono">' . e($order['mpesa_receipt']) . '</span></div>'; } ?>
            <div class="result-row"><strong>Amount paid:</strong> <?= e(money($order['amount'])) ?></div>
            <div class="result-row"><strong>This page:</strong> <button type="button" class="btn-classic btn-sm" data-copy="<?= e($pageUrl) ?>">📋 COPY LINK</button> <a class="btn-classic btn-sm" href="https://wa.me/?text=<?= rawurlencode('My ' . setting('site_name', 'PATADOCS') . ' purchase: ' . $pageUrl) ?>" target="_blank" rel="noopener">💬 SAVE TO WHATSAPP</a></div>
        </div>
        <?php if (accounts_enabled() && $order['status'] === 'paid') { if (!user_current()) { ?>
            <div class="alert alert-info account-cta">👤 <strong>Never lose this purchase:</strong> create a free account (or sign in) and it is on every phone and computer you use.
                <div class="form-actions" style="margin-top:8px;"><a class="btn-classic btn-sm primary" href="<?= e(page_url('account', 'tab=register')) ?>">✨ CREATE ACCOUNT</a><a class="btn-classic btn-sm" href="<?= e(page_url('account')) ?>">SIGN IN</a></div></div>
        <?php } else { echo '<p class="help">👤 Saved to your account <strong>' . e(user_display(user_current())) . '</strong> — available on every device you sign in on.</p>'; } } ?>
        <p class="help">📌 On another phone or browser? Open <a href="<?= e(page_url('recover')) ?>">Recover purchase</a> and enter your M-Pesa code<?= $order['mpesa_receipt'] ? ' (<strong class="mono">' . e($order['mpesa_receipt']) . '</strong>)' : '' ?> — no account needed.</p>
        <?php if ($toReview) { ?>
            <div class="reviews-box" id="rate" style="margin-top:18px;">
                <p class="help">⭐ Help other buyers: once you have opened your document, tell us what you think. Only verified buyers can review.</p>
                <?php foreach ($toReview as $d) { echo review_form_html($order, $d); } ?>
            </div>
        <?php } ?>
        <div style="text-align:center; margin-top:14px;"><a class="btn-classic" href="<?= e(page_url('library')) ?>">📚 MY LIBRARY</a> <a class="btn-classic" href="<?= e(url('')) ?>">🏠 HOME</a></div>
    </div></div>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
