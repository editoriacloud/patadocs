<?php
/** Admin: customer accounts — search, profile, purchases, subscription, suspend, sign-in link, attach a purchase. */
require __DIR__ . '/../includes/init.php';
$admin = require_admin('customers.manage');

if (is_post()) {
    csrf_check();
    $id = post_int('id'); $do = post_str('do', 12);
    $u = db_row('SELECT * FROM users WHERE id = ?', [$id]);
    if (!$u) { flash('error', 'Customer not found.'); redirect(url('admin/customers.php')); }
    $back = url('admin/customers.php?id=' . $id);
    if ($do === 'status') {
        $st = $u['status'] === 'active' ? 'suspended' : 'active';
        db_exec('UPDATE users SET status = ? WHERE id = ?', [$st, $id]);
        if ($st === 'suspended') { user_end_other_sessions($id); }
        log_admin('customer_' . $st, 'user', $id); flash('success', 'Account ' . $st . '.');
    } elseif ($do === 'link') {
        if (!$u['email']) { flash('error', 'This customer has no e-mail address.'); }
        else { $r = user_send_login_link((string)$u['email']); flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Sign-in link sent to ' . $u['email'] . '.' : $r['message']); log_admin('customer_link_sent', 'user', $id); }
    } elseif ($do === 'signout') {
        user_end_other_sessions($id); log_admin('customer_signed_out', 'user', $id); flash('success', 'Signed out on all devices (remembered logins removed).');
    } elseif ($do === 'attach') {
        $ref = trim(post_str('ref', 100));
        $o = order_by_ref($ref) ?: order_by_code(strtoupper($ref)) ?: (preg_match('/^[A-Z0-9]{8,12}$/i', $ref) ? db_row('SELECT * FROM orders WHERE mpesa_receipt = ?', [strtoupper($ref)]) : null);
        if (!$o) { flash('error', 'No order with that invoice, order code or M-Pesa code.'); }
        elseif ($o['user_id'] && (int)$o['user_id'] !== $id) { flash('error', 'That order belongs to another account (#' . (int)$o['user_id'] . ').'); }
        else { db_exec('UPDATE orders SET user_id = ? WHERE id = ?', [$id, $o['id']]); log_admin('customer_order_attached', 'user', $id, $o['order_code']); flash('success', 'Order ' . order_ref($o) . ' added to this account.'); }
    } elseif ($do === 'note') {
        db_exec('UPDATE users SET admin_note = ? WHERE id = ?', [mb_substr(post_str('note', 255), 0, 255) ?: null, $id]); flash('success', 'Note saved.');
    }
    redirect($back);
}

$adm = ['title' => 'Customers', 'active' => 'customers'];

// ---- One customer --------------------------------------------------------------------------------------------
if (get_int('id')) {
    $u = db_row('SELECT * FROM users WHERE id = ?', [get_int('id')]);
    if (!$u) { abort_page(404, 'Customer not found', 'This account does not exist.', [['↩ CUSTOMERS', url('admin/customers.php')]]); }
    $orders = user_orders((int)$u['id']);
    $spent = array_sum(array_map(function ($o) { return $o['status'] === 'paid' ? (float)$o['amount'] : 0; }, $orders));
    $sub = null; foreach ($orders as $o) { if (order_is_pass($o) && order_access_active($o) && (!$sub || $o['access_until'] > $sub['access_until'])) { $sub = $o; } }
    $reqs = db_all('SELECT * FROM recovery_requests WHERE user_id = ? OR (email IS NOT NULL AND email = ?) OR (phone IS NOT NULL AND phone = ?) ORDER BY id DESC LIMIT 10', [$u['id'], (string)$u['email'], (string)$u['phone']]);
    include __DIR__ . '/../includes/admin_header.php'; ?>
    <div class="panel"><div class="panel-header">👤 <?= e(strtoupper(user_display($u))) ?> <?= $u['status'] !== 'active' ? '· SUSPENDED' : '' ?></div><div class="panel-body">
        <div class="flex" style="margin-bottom:12px;"><a class="btn-classic btn-sm" href="customers.php">↩ ALL CUSTOMERS</a>
            <form method="post" style="display:inline;"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$u['id'] ?>"><input type="hidden" name="do" value="link"><button class="btn-classic btn-sm" type="submit" <?= $u['email'] ? '' : 'disabled' ?>>📧 SEND SIGN-IN LINK</button></form>
            <form method="post" style="display:inline;"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$u['id'] ?>"><input type="hidden" name="do" value="signout"><button class="btn-classic btn-sm" type="submit">⎋ SIGN OUT EVERYWHERE</button></form>
            <form method="post" style="display:inline;" onsubmit="return confirm('<?= $u['status'] === 'active' ? 'Suspend this account? They will be signed out.' : 'Re-activate this account?' ?>')"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$u['id'] ?>"><input type="hidden" name="do" value="status"><button class="btn-classic btn-sm <?= $u['status'] === 'active' ? 'danger' : 'success' ?>" type="submit"><?= $u['status'] === 'active' ? '⛔ SUSPEND' : '✅ ACTIVATE' ?></button></form>
        </div>
        <div class="gv-wrap"><table class="gv-table compact"><tbody>
            <tr><td>Name</td><td><?= e($u['name'] ?: '—') ?></td></tr>
            <tr><td>E-mail</td><td><?= e($u['email'] ?: '—') ?> <?= $u['email'] ? ((int)$u['email_verified'] ? status_badge('verified') : '<span class="badge b-orange">not confirmed</span>') : '' ?></td></tr>
            <tr><td>Phone</td><td><?= e($u['phone'] ? '0' . substr((string)$u['phone'], 3) : '—') ?></td></tr>
            <tr><td>Password</td><td><?= $u['password_hash'] ? 'set' : 'none (signs in by e-mail link)' ?></td></tr>
            <tr><td>Joined / last sign-in</td><td><?= e(fmt_date($u['created_at'], true)) ?> · <?= e($u['last_login_at'] ? fmt_date($u['last_login_at'], true) . ' from ' . $u['last_login_ip'] : 'never') ?></td></tr>
            <tr><td>Paid in total</td><td><strong><?= e(money($spent)) ?></strong> · <?= count(array_filter($orders, function ($o) { return $o['status'] === 'paid'; })) ?> paid order(s)</td></tr>
            <tr><td>Subscription</td><td><?= $sub ? status_badge('active') . ' ' . e($sub['item_title']) . ' — until ' . e(fmt_date($sub['access_until'], true)) . ' <a href="subscriptions.php?tab=subscribers&q=' . rawurlencode($sub['order_code']) . '">manage</a>' : '—' ?> · reminders <?= (int)$u['remind_renewal'] ? 'on' : 'off' ?></td></tr>
        </tbody></table></div>
        <div class="form-grid" style="margin-top:12px;">
            <form method="post" class="pd-form"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$u['id'] ?>"><input type="hidden" name="do" value="attach">
                <div class="frow"><label>Add a purchase to this account</label><input type="text" name="ref" maxlength="100" placeholder="M-Pesa code, invoice or DOC-… code" required></div>
                <button class="btn-classic btn-sm primary" type="submit">➕ ADD</button></form>
            <form method="post" class="pd-form"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$u['id'] ?>"><input type="hidden" name="do" value="note">
                <div class="frow"><label>Internal note</label><input type="text" name="note" maxlength="255" value="<?= e($u['admin_note']) ?>"></div>
                <button class="btn-classic btn-sm" type="submit">SAVE NOTE</button></form>
        </div>
        <div class="section-title" style="margin-top:16px;">ORDERS</div>
        <div class="gv-wrap"><table class="gv-table compact"><thead><tr><th>Date</th><th>Item</th><th>Amount</th><th>Status</th><th>M-Pesa / invoice</th><th></th></tr></thead><tbody>
        <?php foreach ($orders as $o) { echo '<tr><td class="nowrap">' . e(fmt_date($o['paid_at'] ?: $o['created_at'], true)) . '</td><td>' . e($o['item_title']) . (order_is_pass($o) ? '<span class="sub">subscription until ' . e(fmt_date($o['access_until'])) . '</span>' : '') . '</td><td>' . e(money($o['amount'])) . '</td><td>' . status_badge($o['status']) . '</td><td class="mono small"><a href="orders.php?id=' . (int)$o['id'] . '">' . e($o['mpesa_receipt'] ?: order_ref($o)) . '</a></td><td>' . ($o['status'] === 'paid' ? '<button type="button" class="btn-classic btn-sm" data-copy="' . e(order_page_url($o)) . '">🔗 LINK</button>' : '') . '</td></tr>'; }
        if (!$orders) { echo '<tr><td colspan="6" class="empty-cell">No orders in this account.</td></tr>'; } ?>
        </tbody></table></div>
        <?php if ($reqs) { ?><div class="section-title" style="margin-top:16px;">RECOVERY REQUESTS</div><ul class="help-list"><?php foreach ($reqs as $r) { echo '<li><a href="recovery.php?id=' . (int)$r['id'] . '">#' . (int)$r['id'] . '</a> ' . status_badge($r['status']) . ' ' . e(fmt_date($r['created_at'], true)) . '</li>'; } ?></ul><?php } ?>
    </div></div>
    <?php include __DIR__ . '/../includes/admin_footer.php'; exit;
}

// ---- List ----------------------------------------------------------------------------------------------------
$q = trim(get_str('q', 100)); $page = max(1, get_int('page', 1));
$where = ['1=1']; $p = [];
if ($q !== '') { $ph = normalize_phone($q); $where[] = '(u.email LIKE ? OR u.name LIKE ? OR u.phone = ?)'; array_push($p, '%' . $q . '%', '%' . $q . '%', $ph ?: '-'); }
$total = (int)db_val('SELECT COUNT(*) FROM users u WHERE ' . implode(' AND ', $where), $p);
$pg = paginate($total, $page, 40);
$rows = db_all("SELECT u.*, (SELECT COUNT(*) FROM orders o WHERE o.user_id = u.id AND o.status = 'paid') paid_n, (SELECT COALESCE(SUM(amount), 0) FROM orders o WHERE o.user_id = u.id AND o.status = 'paid') spent,
                (SELECT MAX(access_until) FROM orders o WHERE o.user_id = u.id AND o.status = 'paid' AND o.pass_days IS NOT NULL) sub_end
                FROM users u WHERE " . implode(' AND ', $where) . ' ORDER BY u.id DESC LIMIT ' . (int)$pg['offset'] . ', 40', $p);
$stats = db_row("SELECT COUNT(*) n, SUM(created_at > NOW() - INTERVAL 30 DAY) new30, SUM(last_login_at > NOW() - INTERVAL 30 DAY) active30 FROM users");
include __DIR__ . '/../includes/admin_header.php'; ?>
<div class="panel"><div class="panel-header">👥 CUSTOMERS</div><div class="panel-body">
    <?php if (!accounts_enabled()) { echo '<div class="alert alert-warn">Customer accounts are switched off (Settings → Sales &amp; access).</div>'; } ?>
    <p class="help" style="margin-bottom:10px;"><?= num($stats['n'] ?? 0) ?> accounts · <?= num($stats['new30'] ?? 0) ?> new in 30 days · <?= num($stats['active30'] ?? 0) ?> signed in during the last 30 days. Accounts are optional — guests buy without one.</p>
    <form method="get" class="flex" style="margin-bottom:10px;"><input type="text" name="q" value="<?= e($q) ?>" placeholder="name, e-mail or phone" style="flex:1; min-width:220px;"><button class="btn-classic btn-sm" type="submit">🔍 SEARCH</button></form>
    <div class="gv-wrap"><table class="gv-table compact"><thead><tr><th>Customer</th><th>Contact</th><th>Paid orders</th><th>Spent</th><th>Subscription</th><th>Joined</th><th>Last sign-in</th></tr></thead><tbody>
    <?php foreach ($rows as $u) {
        $subOn = $u['sub_end'] && strtotime((string)$u['sub_end']) > time();
        echo '<tr><td><a href="?id=' . (int)$u['id'] . '"><strong>' . e(user_display($u)) . '</strong></a>' . ($u['status'] !== 'active' ? ' ' . status_badge('disabled') : '') . '</td><td class="small">' . e($u['email'] ?: '') . ($u['phone'] ? '<span class="sub">0' . e(substr((string)$u['phone'], 3)) . '</span>' : '') . '</td><td class="num">' . num($u['paid_n']) . '</td><td class="nowrap">' . e(money($u['spent'])) . '</td><td>' . ($subOn ? status_badge('active') . '<span class="sub">until ' . e(fmt_date($u['sub_end'])) . '</span>' : '—') . '</td><td class="nowrap">' . e(fmt_date($u['created_at'])) . '</td><td class="nowrap">' . e($u['last_login_at'] ? time_ago($u['last_login_at']) : '—') . '</td></tr>';
    }
    if (!$rows) { echo '<tr><td colspan="7" class="empty-cell">No customer accounts yet.</td></tr>'; } ?>
    </tbody></table></div>
    <?= pager_html($pg, url('admin/customers.php'), array_filter(['q' => $q])) ?>
</div></div>
<?php include __DIR__ . '/../includes/admin_footer.php'; ?>
