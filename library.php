<?php
/**
 * PATADOCS — My Library: every purchase and pass made (or recovered) on this device, with DOWNLOAD and READ ONLINE.
 * No account: the device remembers its orders in an HttpOnly cookie (includes/library.php). Another device → Recover.
 */
require __DIR__ . '/includes/init.php';

if (is_post() && post_str('action', 10) === 'forget') {
    csrf_check();
    library_remove(strtoupper(post_str('o', 20)));
    flash('success', 'Removed from this device. You can always get it back with “Recover purchase”.');
    redirect(page_url('library'), 303);
}

$orders = library_orders();
// Pending orders: ask the Hub once (a payment that arrived after the buyer left the page)
foreach ($orders as $i => $o) { if (in_array($o['status'], ['pending'], true)) { $orders[$i] = order_refresh($o); } }
$paid = array_values(array_filter($orders, function ($o) { return $o['status'] === 'paid'; }));
$pending = array_values(array_filter($orders, function ($o) { return $o['status'] === 'pending'; }));
$passes = array_values(array_filter($paid, 'order_is_pass'));
$buys = array_values(array_filter($paid, function ($o) { return !order_is_pass($o); }));

$meta = ['title' => 'My Library', 'robots' => 'noindex,nofollow', 'nav' => 'library', 'canonical' => page_url('library'),
    'description' => 'Your purchased documents on this device — download or read online any time.'];
include __DIR__ . '/includes/header.php';
?>
<section class="page-section active" id="page-library">
    <div class="panel"><div class="panel-header green">📚 MY LIBRARY</div>
    <div class="panel-body">
        <?= in_app_notice_html(page_url('library')) ?>
        <?php if (!$orders) { ?>
            <div class="empty-state">
                <div style="font-size:3rem;">📚</div>
                <p class="desc-text"><strong>Nothing here yet on this device.</strong> Documents you buy appear here automatically — download them or read them online any time, no account needed.</p>
                <p class="help">Bought on another phone or browser, or cleared your browser? <?= accounts_enabled() && !user_current() ? '<a href="' . e(page_url('account')) . '">Sign in</a>, or recover' : 'Recover' ?> it with your M-Pesa code.</p>
                <div class="form-actions" style="justify-content:center;"><a class="btn-classic primary" href="<?= e(page_url('recover')) ?>">🧾 RECOVER A PURCHASE</a><a class="btn-classic" href="<?= e(page_url('search')) ?>">🔍 BROWSE DOCUMENTS</a></div>
            </div>
        <?php } ?>

        <?php foreach ($passes as $o) { ?>
            <div class="doc-selected owned-doc">
                <div class="lbl">Subscription</div>
                <div class="name"><?= e($o['item_title']) ?></div>
                <div class="doc-facts"><span><?= order_access_active($o) ? '🟢 ' : '⚪ ' ?><?= e(pass_label($o)) ?></span><span>Invoice <?= e(order_ref($o)) ?></span></div>
                <?php if (order_access_active($o)) { ?><div class="help">Open any paid document and press <strong>Download with my subscription</strong>.</div><?php } ?>
            </div>
        <?php } ?>

        <?php foreach ($buys as $o) { $links = order_download_links($o); ?>
            <div class="library-order">
                <div class="library-order-head"><span class="mono"><?= e(order_ref($o)) ?></span> · <?= e(fmt_date($o['paid_at'])) ?> · <?= e(money($o['amount'])) ?><?= $o['collection_id'] ? ' · bundle' : '' ?>
                    <a class="small" href="<?= e(order_page_url($o)) ?>" style="margin-left:auto;">receipt</a></div>
                <?php if (!$links) { echo '<div class="help">' . (order_access_active($o) ? 'The documents of this order are no longer available — please contact us.' : 'Access period ended.') . '</div>'; } ?>
                <?php foreach ($links as $l) { ?>
                    <div class="library-item">
                        <div class="library-title"><strong><?= e($l['title']) ?></strong><div class="muted small"><?= e($l['format']) ?></div></div>
                        <div class="owned-actions">
                            <?php if ($l['available']) { ?>
                                <a class="btn-classic success btn-sm" href="<?= e($l['url']) ?>">⬇ DOWNLOAD</a>
                                <?php if ($l['read']) { ?><a class="btn-classic primary btn-sm" href="<?= e($l['read']) ?>">📖 READ</a><?php } ?>
                            <?php } else { echo '<span class="badge b-orange">temporarily unavailable</span>'; } ?>
                        </div>
                    </div>
                <?php } ?>
            </div>
        <?php } ?>

        <?php if ($pending) { ?>
            <div class="section-title">⏳ WAITING FOR PAYMENT CONFIRMATION</div>
            <?php foreach ($pending as $o) { ?>
                <div class="result-area" style="margin-bottom:8px;"><div class="result-row"><strong><?= e($o['item_title']) ?></strong> <span class="muted"><?= e(money($o['amount'])) ?> · started <?= e(time_ago($o['created_at'])) ?></span>
                    <a class="btn-classic warning btn-sm" style="margin-left:auto;" href="<?= e(url('payment.php?' . order_qs($o))) ?>">🔄 CHECK / PAY</a></div></div>
            <?php } ?>
            <p class="help">Paid but still waiting here? M-Pesa confirmations usually arrive within a minute. You can also <a href="<?= e(page_url('recover')) ?>">enter your M-Pesa code</a>.</p>
        <?php } ?>

        <?php if ($orders && accounts_enabled() && user_current()) { ?>
            <p class="help" style="margin-top:16px;">👤 Signed in as <strong><?= e(user_display(user_current())) ?></strong> — this library is the same on every device you sign in on. <a href="<?= e(page_url('account')) ?>">My account &amp; subscription</a></p>
        <?php } elseif ($orders && accounts_enabled()) { ?>
            <div class="alert alert-info" style="margin-top:16px;">🔒 This library is kept in this browser. <strong>Keep it safe on every device:</strong> <a href="<?= e(page_url('account', 'tab=register')) ?>">create a free account</a> or <a href="<?= e(page_url('account')) ?>">sign in</a> — your purchases join it automatically. (Or use <a href="<?= e(page_url('recover')) ?>">Recover purchase</a> with your M-Pesa code on a new phone.)</div>
        <?php } elseif ($orders) { ?>
            <p class="help" style="margin-top:16px;">🔒 Your library is kept in this browser — no account or password. On a new phone, use <a href="<?= e(page_url('recover')) ?>">Recover purchase</a> with your M-Pesa code and it appears here again.</p>
        <?php } ?>
    </div></div>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
