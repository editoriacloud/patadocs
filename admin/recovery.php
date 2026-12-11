<?php
/**
 * Admin: recovery requests — customers who say they paid but cannot get their document. Each request shows the
 * orders that most likely belong to it (same M-Pesa code, phone, e-mail, or amount on the same day); one click
 * unlocks it and e-mails the customer. Unpaid matches link to the order, where the payment can be confirmed manually.
 */
require __DIR__ . '/../includes/init.php';
$admin = require_admin('orders.view');

if (is_post()) {
    csrf_check();
    require_admin('orders.manage');
    $r = db_row('SELECT * FROM recovery_requests WHERE id = ?', [post_int('id')]);
    if (!$r) { flash('error', 'Request not found.'); redirect(url('admin/recovery.php')); }
    $do = post_str('do', 10);
    if ($do === 'resolve') {
        $o = order_get(post_int('order_id'));
        if (!$o || $o['status'] !== 'paid') { flash('error', 'Only a PAID order can be given to the customer. Open the order and confirm the payment first.'); }
        else { recovery_request_resolve($r, $o, $admin['name'] ?? 'admin'); log_admin('recovery_resolved', 'recovery', $r['id'], $o['order_code']); flash('success', 'Request #' . $r['id'] . ' resolved' . ($r['email'] ? ' — the customer was e-mailed.' : '.') . ' Customer link: ' . order_page_url($o)); }
    } elseif ($do === 'retry') {
        $r = recovery_request_try($r); flash($r['status'] === 'found' ? 'success' : 'error', $r['status'] === 'found' ? 'Found it automatically — the customer was notified.' : 'Still no confirmed payment for these details.');
    } elseif ($do === 'close') {
        db_exec("UPDATE recovery_requests SET status = 'closed', admin_note = ?, resolved_at = NOW() WHERE id = ?", [mb_substr(post_str('note', 255), 0, 255) ?: 'Closed', $r['id']]);
        log_admin('recovery_closed', 'recovery', $r['id']); flash('success', 'Request closed.');
    } elseif ($do === 'reopen') {
        db_exec("UPDATE recovery_requests SET status = 'open', resolved_at = NULL WHERE id = ?", [$r['id']]); flash('success', 'Request re-opened.');
    }
    redirect(url('admin/recovery.php?id=' . $r['id']));
}

$adm = ['title' => 'Recovery requests', 'active' => 'recovery'];
include __DIR__ . '/../includes/admin_header.php';
$canManage = admin_can('orders.manage');

if (get_int('id') && ($r = db_row('SELECT * FROM recovery_requests WHERE id = ?', [get_int('id')]))) {
    $cands = recovery_candidates($r); ?>
    <div class="panel"><div class="panel-header orange">🛟 RECOVERY REQUEST #<?= (int)$r['id'] ?> · <?= e(strtoupper($r['status'])) ?></div><div class="panel-body">
        <div class="flex" style="margin-bottom:12px;"><a class="btn-classic btn-sm" href="recovery.php">↩ ALL REQUESTS</a>
        <?php if ($canManage) { if ($r['status'] === 'open') { ?>
            <form method="post" style="display:inline;"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="do" value="retry"><button class="btn-classic btn-sm warning" type="submit">🔄 SEARCH AGAIN NOW</button></form>
            <form method="post" class="flex" style="display:inline-flex;"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="do" value="close"><input type="text" name="note" maxlength="255" placeholder="reason (e.g. paid elsewhere, refunded)"><button class="btn-classic btn-sm danger" type="submit">CLOSE</button></form>
        <?php } else { ?>
            <form method="post" style="display:inline;"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="do" value="reopen"><button class="btn-classic btn-sm" type="submit">RE-OPEN</button></form>
        <?php } } ?></div>
        <div class="gv-wrap"><table class="gv-table compact"><tbody>
            <tr><td>M-Pesa code</td><td class="mono"><?= e($r['receipt'] ?: '—') ?></td></tr>
            <tr><td>Phone</td><td><?= e($r['phone'] ? '0' . substr((string)$r['phone'], 3) : '—') ?><?= $r['phone'] ? ' <a class="small" target="_blank" rel="noopener" href="https://wa.me/' . e($r['phone']) . '">WhatsApp</a>' : '' ?></td></tr>
            <tr><td>E-mail</td><td><?= e($r['email'] ?: '—') ?></td></tr>
            <tr><td>Amount / day</td><td><?= $r['amount'] !== null ? e(money($r['amount'])) : '—' ?> · <?= e($r['paid_on'] ?: '—') ?></td></tr>
            <tr><td>Document</td><td><?= e($r['doc_hint'] ?: '—') ?></td></tr>
            <tr><td>Message</td><td><?= nl2br(e($r['message'] ?: '—')) ?></td></tr>
            <tr><td>Automatic checks</td><td><?= (int)$r['attempts'] ?> · last <?= e($r['last_try_at'] ? time_ago($r['last_try_at']) : 'never') ?></td></tr>
            <tr><td>Received</td><td><?= e(fmt_date($r['created_at'], true)) ?> from <?= e($r['ip']) ?><?= $r['user_id'] ? ' · <a href="customers.php?id=' . (int)$r['user_id'] . '">signed-in customer</a>' : '' ?></td></tr>
            <?php if ($r['order_id']) { echo '<tr><td>Resolved with</td><td><a href="orders.php?id=' . (int)$r['order_id'] . '">order #' . (int)$r['order_id'] . '</a> · ' . e($r['admin_note']) . '</td></tr>'; } ?>
        </tbody></table></div>
        <div class="section-title" style="margin-top:16px;">LIKELY MATCHING ORDERS</div>
        <div class="gv-wrap"><table class="gv-table compact"><thead><tr><th>Order</th><th>Item</th><th>Amount</th><th>Status</th><th>Phone / receipt</th><th>Created</th><th>Why</th><th></th></tr></thead><tbody>
        <?php foreach ($cands as $o) {
            echo '<tr><td><a href="orders.php?id=' . (int)$o['id'] . '">' . e(order_ref($o)) . '</a></td><td>' . e($o['item_title']) . '</td><td>' . e(money($o['amount'])) . '</td><td>' . status_badge($o['status']) . '</td><td class="small">' . e($o['phone'] ? '0' . substr((string)$o['phone'], 3) : '—') . '<span class="sub mono">' . e($o['mpesa_receipt'] ?: '') . '</span></td><td class="nowrap">' . e(fmt_date($o['created_at'], true)) . '</td><td class="small">' . e($o['why']) . '</td><td class="actions">';
            if ($canManage && $r['status'] === 'open') {
                echo $o['status'] === 'paid'
                    ? '<form method="post">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><input type="hidden" name="do" value="resolve"><input type="hidden" name="order_id" value="' . (int)$o['id'] . '"><button class="btn-classic btn-sm success" type="submit">✅ GIVE TO CUSTOMER</button></form>'
                    : '<a class="btn-classic btn-sm warning" href="orders.php?id=' . (int)$o['id'] . '">CONFIRM PAYMENT…</a>';
            }
            echo '</td></tr>';
        }
        if (!$cands) { echo '<tr><td colspan="8" class="empty-cell">No matching orders. Check your M-Pesa / Payment Hub statement for the code, then use <a href="orders.php">Orders</a> or <a href="edit-document.php">Give free access</a> on the document.</td></tr>'; } ?>
        </tbody></table></div>
        <p class="help">Unpaid order but the money arrived? Open it and press <strong>Confirm payment manually</strong> with the M-Pesa code from your statement, then come back and press <strong>Give to customer</strong>.</p>
    </div></div>
<?php } else {
    $st = in_array(get_str('status', 8), ['found', 'closed', 'all'], true) ? get_str('status', 8) : 'open';
    $rows = db_all('SELECT * FROM recovery_requests' . ($st === 'all' ? '' : ' WHERE status = ?') . ' ORDER BY id DESC LIMIT 200', $st === 'all' ? [] : [$st]);
    $c = db_row("SELECT SUM(status = 'open') open_n, SUM(status = 'found' AND resolved_at > NOW() - INTERVAL 30 DAY) found30, SUM(status = 'found' AND admin_note LIKE 'Found automatically%' AND resolved_at > NOW() - INTERVAL 30 DAY) auto30 FROM recovery_requests"); ?>
    <div class="panel"><div class="panel-header orange">🛟 RECOVERY REQUESTS</div><div class="panel-body">
        <p class="help" style="margin-bottom:10px;"><strong><?= num($c['open_n'] ?? 0) ?></strong> open · <?= num($c['found30'] ?? 0) ?> solved in 30 days (<?= num($c['auto30'] ?? 0) ?> automatically). Open requests are searched again every 10 minutes for 3 days (Automation → Purchase recovery).</p>
        <div class="flex" style="margin-bottom:10px;"><?php foreach (['open' => 'Open', 'found' => 'Found', 'closed' => 'Closed', 'all' => 'All'] as $k => $lab) { echo '<a class="btn-classic btn-sm' . ($st === $k ? ' active-toggle' : '') . '" href="?status=' . $k . '">' . $lab . '</a>'; } ?></div>
        <div class="gv-wrap"><table class="gv-table compact"><thead><tr><th>#</th><th>Customer</th><th>M-Pesa code</th><th>Amount</th><th>Document</th><th>Status</th><th>Received</th><th></th></tr></thead><tbody>
        <?php foreach ($rows as $r) { echo '<tr><td><a href="?id=' . (int)$r['id'] . '">#' . (int)$r['id'] . '</a></td><td class="small">' . e(trim(($r['phone'] ? '0' . substr((string)$r['phone'], 3) : '') . ' ' . ($r['email'] ?: '')) ?: '—') . '</td><td class="mono">' . e($r['receipt'] ?: '—') . '</td><td>' . ($r['amount'] !== null ? e(money($r['amount'])) : '—') . '</td><td>' . e(excerpt((string)$r['doc_hint'], 50) ?: '—') . '</td><td>' . status_badge($r['status'] === 'open' ? 'pending' : $r['status']) . '</td><td class="nowrap">' . e(time_ago($r['created_at'])) . '</td><td><a class="btn-classic btn-sm" href="?id=' . (int)$r['id'] . '">OPEN</a></td></tr>'; }
        if (!$rows) { echo '<tr><td colspan="8" class="empty-cell">No requests here. 🎉</td></tr>'; } ?>
        </tbody></table></div>
    </div></div>
<?php }
include __DIR__ . '/../includes/admin_footer.php'; ?>
