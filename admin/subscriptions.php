<?php
/**
 * Admin: subscription management — overview (active subscribers, revenue, renewals), subscribers (extend, end,
 * resend link), plans (create, edit, price, daily limit, features, badge, order, on/off) and gifting a subscription.
 */
require __DIR__ . '/../includes/init.php';
$admin = require_admin('orders.view');
$tab = in_array(get_str('tab', 12), ['subscribers', 'plans'], true) ? get_str('tab', 12) : 'overview';
$back = url('admin/subscriptions.php?tab=' . $tab);

if (is_post()) {
    csrf_check();
    require_admin('orders.manage');
    $do = post_str('do', 12); $id = post_int('id');
    if ($do === 'plan_save') {
        $name = trim(post_str('name', 100)); $days = max(1, min(3650, post_int('days'))); $price = round((float)post_str('price', 12), 2);
        if ($name === '' || $price <= 0) { flash('error', 'A plan needs a name and a price above 0.'); redirect($back . ($id ? '&id=' . $id : '')); }
        $vals = [$name, $days, $price, max(0, min(1000, post_int('docs_per_day'))), mb_substr(post_str('description', 255), 0, 255) ?: null, mb_substr((string)($_POST['features'] ?? ''), 0, 2000) ?: null, mb_substr(post_str('badge', 40), 0, 40) ?: null, post_int('active') ? 1 : 0, post_int('sort_order')];
        if ($id) { db_exec('UPDATE plans SET name = ?, days = ?, price = ?, docs_per_day = ?, description = ?, features = ?, badge = ?, active = ?, sort_order = ? WHERE id = ?', array_merge($vals, [$id])); }
        else { $id = db_insert('INSERT INTO plans (name, days, price, docs_per_day, description, features, badge, active, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', $vals); }
        log_admin('plan_saved', 'plan', $id, $name . ' · ' . money($price));
        flash('success', 'Plan saved.' . (setting('pass_enabled', '0') !== '1' ? ' Subscriptions are switched OFF — turn them on in Settings → Sales & access.' : ''));
        redirect(url('admin/subscriptions.php?tab=plans'));
    }
    if ($do === 'plan_delete') {
        if (db_val('SELECT id FROM orders WHERE plan_id = ? LIMIT 1', [$id])) { db_exec('UPDATE plans SET active = 0 WHERE id = ?', [$id]); flash('success', 'This plan has subscribers, so it was switched off instead of deleted.'); }
        else { db_exec('DELETE FROM plans WHERE id = ?', [$id]); flash('success', 'Plan deleted.'); }
        log_admin('plan_deleted', 'plan', $id);
        redirect(url('admin/subscriptions.php?tab=plans'));
    }
    if ($do === 'extend' || $do === 'end') {
        $o = order_get($id);
        if (!$o || !order_is_pass($o) || $o['status'] !== 'paid') { flash('error', 'Subscription not found.'); redirect($back); }
        if ($do === 'extend') {
            $d = max(1, min(366, post_int('days', 7)));
            db_exec('UPDATE orders SET access_until = (GREATEST(COALESCE(access_until, NOW()), NOW()) + INTERVAL ? DAY), remind_stage = 0 WHERE id = ?', [$d, $id]);
            log_admin('subscription_extended', 'order', $o['order_code'], '+' . $d . ' days'); flash('success', 'Extended by ' . $d . ' day(s): ' . order_ref($o) . '.');
        } else {
            db_exec('UPDATE orders SET access_until = NOW(), remind_stage = 3 WHERE id = ?', [$id]);
            log_admin('subscription_ended', 'order', $o['order_code']); flash('success', 'Subscription ended: ' . order_ref($o) . '.');
        }
        redirect(url('admin/subscriptions.php?tab=subscribers'));
    }
    if ($do === 'grant') {
        $plan = plan_get(post_int('plan_id'));
        $contact = trim(post_str('contact', 190)); $days = post_int('days') ?: ($plan['days'] ?? 0);
        if ($days < 1) { flash('error', 'Choose a plan or a number of days.'); redirect($back); }
        $email = strpos($contact, '@') !== false ? mb_strtolower($contact) : ''; $phone = $email === '' ? normalize_phone($contact) : '';
        $u = $contact !== '' ? user_find($contact) : null;
        $title = setting('site_name', 'PATADOCS') . ' ' . ($plan ? $plan['name'] : $days . '-day subscription') . ' (gift)';
        $o = order_create(['type' => 'pass', 'id' => $plan['id'] ?? 0, 'plan_id' => $plan['id'] ?? null, 'days' => $days, 'user_id' => $u ? (int)$u['id'] : null, 'title' => $title, 'amount' => 0, 'currency' => setting('currency', 'KES')], $phone, $email, mb_substr(post_str('note', 120), 0, 120), null);
        db_exec("UPDATE orders SET status = 'paid', paid_at = NOW(), access_until = (NOW() + INTERVAL ? DAY), source = 'grant', hub_status = 'gift from admin', expires_at = NULL WHERE id = ?", [$days, $o['id']]);
        $o = order_get((int)$o['id']);
        if ($email !== '') { order_notify($o); }
        log_admin('subscription_granted', 'order', $o['order_code'], $days . ' days · ' . $contact);
        flash('success', 'Gift subscription created' . ($u ? ' and added to the account of ' . user_display($u) : '') . '. Customer link: ' . order_page_url($o));
        redirect(url('admin/subscriptions.php?tab=subscribers'));
    }
    redirect($back);
}

$adm = ['title' => 'Subscriptions', 'active' => 'subscriptions'];
include __DIR__ . '/../includes/admin_header.php';
$box = function ($label, $value, $sub = '') { return '<div class="stat-box"><div class="stat-label">' . e($label) . '</div><div class="stat-value">' . $value . '</div>' . ($sub !== '' ? '<div class="stat-sub">' . $sub . '</div>' : '') . '</div>'; };
$plansAll = pass_plans(true);
$canManage = admin_can('orders.manage');
?>
<div class="panel"><div class="panel-header green">🎟️ SUBSCRIPTIONS</div><div class="panel-body">
    <?php if (setting('pass_enabled', '0') !== '1') { echo '<div class="alert alert-warn">Subscriptions are <strong>switched off</strong> — customers cannot buy them. Turn them on in <a href="' . e(url('admin/settings.php?tab=sales')) . '">Settings → Sales &amp; access</a>.</div>'; } ?>
    <div class="flex" style="margin-bottom:14px;">
        <?php foreach (['overview' => '📊 Overview', 'subscribers' => '👥 Subscribers', 'plans' => '🗂️ Plans'] as $k => $lab) { echo '<a class="btn-classic btn-sm' . ($tab === $k ? ' active-toggle' : '') . '" href="?tab=' . $k . '">' . $lab . '</a>'; } ?>
        <a class="btn-classic btn-sm" target="_blank" href="<?= e(page_url('premium')) ?>">↗ PLANS PAGE</a>
    </div>

<?php if ($tab === 'overview') {
    $activeN = (int)db_val("SELECT COUNT(DISTINCT COALESCE(CONCAT('u', user_id), CONCAT('o', id))) FROM orders WHERE status = 'paid' AND pass_days IS NOT NULL AND access_until > NOW()");
    $paidActive = (int)db_val("SELECT COUNT(DISTINCT COALESCE(CONCAT('u', user_id), CONCAT('o', id))) FROM orders WHERE status = 'paid' AND pass_days IS NOT NULL AND access_until > NOW() AND amount > 0");
    $rev30 = (float)db_val("SELECT COALESCE(SUM(amount), 0) FROM orders WHERE status = 'paid' AND pass_days IS NOT NULL AND paid_at > NOW() - INTERVAL 30 DAY");
    $revAll = (float)db_val("SELECT COALESCE(SUM(amount), 0) FROM orders WHERE status = 'paid' AND pass_days IS NOT NULL");
    $new30 = (int)db_val("SELECT COUNT(*) FROM orders WHERE status = 'paid' AND pass_days IS NOT NULL AND amount > 0 AND paid_at > NOW() - INTERVAL 30 DAY");
    $expiring = (int)db_val("SELECT COUNT(*) FROM orders WHERE status = 'paid' AND pass_days IS NOT NULL AND access_until BETWEEN NOW() AND NOW() + INTERVAL 7 DAY");
    // Renewal rate: subscriptions that ended in the last 60 days and were followed by another paid one (same account or renewal chain)
    $ended = db_all("SELECT id, user_id, access_until FROM orders WHERE status = 'paid' AND pass_days IS NOT NULL AND amount > 0 AND access_until BETWEEN NOW() - INTERVAL 60 DAY AND NOW()");
    $renewed = 0;
    foreach ($ended as $x) { if (db_val("SELECT id FROM orders WHERE status = 'paid' AND pass_days IS NOT NULL AND id <> ? AND paid_at > ? - INTERVAL 30 DAY AND (renews_order_id = ? OR (user_id IS NOT NULL AND user_id = ?)) LIMIT 1", [$x['id'], $x['access_until'], $x['id'], (int)$x['user_id']])) { $renewed++; } }
    $byPlan = db_all("SELECT p.id, p.name, p.days, p.price, p.active,
            (SELECT COUNT(*) FROM orders o WHERE o.plan_id = p.id AND o.status = 'paid' AND o.access_until > NOW()) active_n,
            (SELECT COUNT(*) FROM orders o WHERE o.plan_id = p.id AND o.status = 'paid' AND o.amount > 0 AND o.paid_at > NOW() - INTERVAL 30 DAY) sold30,
            (SELECT COALESCE(SUM(o.amount), 0) FROM orders o WHERE o.plan_id = p.id AND o.status = 'paid' AND o.paid_at > NOW() - INTERVAL 30 DAY) rev30
        FROM plans p ORDER BY p.sort_order, p.price"); ?>
    <div class="grid-4" style="margin-bottom:18px;">
        <?= $box('Active subscribers', num($activeN), num($paidActive) . ' paying · ' . num($activeN - $paidActive) . ' gifts / rewards') ?>
        <?= $box('Subscription revenue (30 days)', e(money($rev30)), num($new30) . ' payments · all time ' . e(money($revAll))) ?>
        <?= $box('Ending in 7 days', num($expiring), '<a href="?tab=subscribers&f=expiring">see who</a> — reminders go out automatically') ?>
        <?= $box('Renewal rate (60 days)', $ended ? (int)round(100 * $renewed / count($ended)) . '%' : '—', num($renewed) . ' of ' . num(count($ended)) . ' ended subscriptions renewed') ?>
    </div>
    <div class="section-title">PLANS — LAST 30 DAYS</div>
    <div class="gv-wrap"><table class="gv-table compact"><thead><tr><th>Plan</th><th>Period</th><th>Price</th><th>Active now</th><th>Sold (30 d)</th><th>Revenue (30 d)</th><th>Status</th></tr></thead><tbody>
    <?php foreach ($byPlan as $p) { echo '<tr><td><a href="?tab=plans&id=' . (int)$p['id'] . '">' . e($p['name']) . '</a></td><td>' . e(plan_period((int)$p['days'])) . '</td><td>' . e(money($p['price'])) . '</td><td class="num">' . num($p['active_n']) . '</td><td class="num">' . num($p['sold30']) . '</td><td class="num">' . e(money($p['rev30'])) . '</td><td>' . ((int)$p['active'] ? status_badge('active') : status_badge('hidden')) . '</td></tr>'; }
    if (!$byPlan) { echo '<tr><td colspan="7" class="empty-cell">No plans yet — <a href="?tab=plans">create one</a>.</td></tr>'; } ?>
    </tbody></table></div>
    <?php if ($canManage) { ?>
    <div class="section-title" style="margin-top:20px;">🎁 GIVE A SUBSCRIPTION</div>
    <form method="post" class="pd-form"><?= csrf_field() ?><input type="hidden" name="do" value="grant">
        <div class="form-grid">
            <div class="frow"><label>Plan</label><select name="plan_id"><option value="0">— custom number of days —</option><?php foreach ($plansAll as $p) { echo '<option value="' . $p['id'] . '">' . e($p['name'] . ' (' . plan_period($p['days']) . ')') . '</option>'; } ?></select></div>
            <div class="frow"><label>Days <span class="muted">(only for custom)</span></label><input type="number" name="days" min="1" max="3650"></div>
            <div class="frow"><label>Customer e-mail or phone</label><input type="text" name="contact" maxlength="190" placeholder="added to their account if they have one"></div>
            <div class="frow"><label>Note</label><input type="text" name="note" maxlength="120" placeholder="e.g. compensation, prize, teacher partner"></div>
        </div>
        <div class="form-actions"><button class="btn-classic success" type="submit">🎁 CREATE GIFT SUBSCRIPTION</button></div>
        <p class="help">You get a link to send by WhatsApp / SMS. With an e-mail address, the customer also receives it by e-mail.</p>
    </form>
    <?php } ?>

<?php } elseif ($tab === 'subscribers') {
    $f = in_array(get_str('f', 10), ['expiring', 'ended', 'all'], true) ? get_str('f', 10) : 'active';
    $q = trim(get_str('q', 100));
    $where = ["o.status = 'paid'", 'o.pass_days IS NOT NULL']; $p = [];
    if ($f === 'active') { $where[] = 'o.access_until > NOW()'; }
    elseif ($f === 'expiring') { $where[] = 'o.access_until BETWEEN NOW() AND NOW() + INTERVAL 7 DAY'; }
    elseif ($f === 'ended') { $where[] = 'o.access_until <= NOW()'; }
    if ($q !== '') { $ph = normalize_phone($q); $where[] = '(o.order_code = ? OR o.invoice_ref = ? OR o.mpesa_receipt = ? OR o.email = ? OR u.email = ? OR o.phone = ? OR u.phone = ? OR u.name LIKE ?)'; array_push($p, strtoupper($q), $q, strtoupper($q), $q, $q, $ph ?: '-', $ph ?: '-', '%' . $q . '%'); }
    $page = max(1, get_int('page', 1));
    $total = (int)db_val('SELECT COUNT(*) FROM orders o LEFT JOIN users u ON u.id = o.user_id WHERE ' . implode(' AND ', $where), $p);
    $pg = paginate($total, $page, 40);
    $rows = db_all('SELECT o.*, u.name AS u_name, u.email AS u_email, u.phone AS u_phone, (SELECT COUNT(DISTINCT document_id) FROM download_logs l WHERE l.order_id = o.id AND l.created_at > NOW() - INTERVAL 1 DAY) AS today
                    FROM orders o LEFT JOIN users u ON u.id = o.user_id WHERE ' . implode(' AND ', $where) . ' ORDER BY o.access_until ' . ($f === 'ended' ? 'DESC' : 'ASC') . ' LIMIT ' . (int)$pg['offset'] . ', 40', $p); ?>
    <form method="get" class="flex" style="margin-bottom:10px;"><input type="hidden" name="tab" value="subscribers">
        <?php foreach (['active' => 'Active', 'expiring' => 'Ending in 7 days', 'ended' => 'Ended', 'all' => 'All'] as $k => $lab) { echo '<a class="btn-classic btn-sm' . ($f === $k ? ' active-toggle' : '') . '" href="?tab=subscribers&f=' . $k . '">' . $lab . '</a>'; } ?>
        <input type="hidden" name="f" value="<?= e($f) ?>"><input type="text" name="q" value="<?= e($q) ?>" placeholder="phone, e-mail, name, M-Pesa code, invoice" style="flex:1; min-width:200px;"><button class="btn-classic btn-sm" type="submit">🔍</button>
    </form>
    <div class="gv-wrap"><table class="gv-table compact"><thead><tr><th>Subscriber</th><th>Plan</th><th>Started</th><th>Ends</th><th>Today</th><th>Paid</th><th>Actions</th></tr></thead><tbody>
    <?php foreach ($rows as $o) {
        $who = trim(($o['u_name'] ?: $o['customer_name'] ?: '') . ' ');
        $contact = trim(($o['u_email'] ?: $o['email'] ?: '') . ' ' . (($o['u_phone'] ?: $o['phone']) ? '0' . substr((string)($o['u_phone'] ?: $o['phone']), 3) : ''));
        $active = order_access_active($o);
        echo '<tr><td>' . ($who !== '' ? e($who) : '<span class="muted">guest</span>') . ($o['user_id'] ? ' <a class="small" href="customers.php?id=' . (int)$o['user_id'] . '">account</a>' : '') . '<span class="sub">' . e($contact ?: '—') . '</span></td>'
           . '<td>' . e($o['item_title']) . '<span class="sub">' . e(plan_period((int)$o['pass_days'])) . ($o['source'] !== 'checkout' ? ' · ' . e($o['source']) : '') . '</span></td>'
           . '<td class="nowrap">' . e(fmt_date($o['paid_at'])) . '</td><td class="nowrap">' . ($active ? status_badge('active') : status_badge('expired')) . '<span class="sub">' . e(fmt_date($o['access_until'], true)) . '</span></td>'
           . '<td class="num">' . (int)$o['today'] . ' / ' . order_docs_per_day($o) . '</td><td class="nowrap">' . e(money($o['amount'])) . '<span class="sub"><a href="orders.php?id=' . (int)$o['id'] . '">' . e($o['mpesa_receipt'] ?: order_ref($o)) . '</a></span></td><td class="actions">';
        if ($canManage) {
            echo '<form method="post" style="display:inline-flex; gap:4px;">' . csrf_field() . '<input type="hidden" name="do" value="extend"><input type="hidden" name="id" value="' . (int)$o['id'] . '"><input type="number" name="days" value="7" min="1" max="366" style="width:58px;"><button class="btn-classic btn-sm success" type="submit" title="Add days">+ DAYS</button></form>';
            if ($active) { echo '<form method="post" style="display:inline;" onsubmit="return confirm(\'End this subscription now?\')">' . csrf_field() . '<input type="hidden" name="do" value="end"><input type="hidden" name="id" value="' . (int)$o['id'] . '"><button class="btn-classic btn-sm danger" type="submit">END</button></form>'; }
        }
        echo '<button type="button" class="btn-classic btn-sm" data-copy="' . e(order_page_url($o)) . '" title="Copy the customer link">🔗</button></td></tr>';
    }
    if (!$rows) { echo '<tr><td colspan="7" class="empty-cell">No subscriptions here.</td></tr>'; } ?>
    </tbody></table></div>
    <?= pager_html($pg, url('admin/subscriptions.php'), array_filter(['tab' => 'subscribers', 'f' => $f, 'q' => $q])) ?>

<?php } else {
    $edit = get_int('id') ? (db_row('SELECT * FROM plans WHERE id = ?', [get_int('id')]) ?: null) : null;
    $rows = db_all("SELECT p.*, (SELECT COUNT(*) FROM orders o WHERE o.plan_id = p.id AND o.status = 'paid') sold FROM plans p ORDER BY p.sort_order, p.price"); ?>
    <div class="gv-wrap"><table class="gv-table compact"><thead><tr><th>Order</th><th>Plan</th><th>Period</th><th>Price</th><th>Per day</th><th>Docs / day</th><th>Sold</th><th>Status</th><th>Actions</th></tr></thead><tbody>
    <?php foreach ($rows as $p) {
        echo '<tr><td class="num">' . (int)$p['sort_order'] . '</td><td><strong>' . e($p['name']) . '</strong>' . ($p['badge'] ? ' <span class="badge b-orange">' . e($p['badge']) . '</span>' : '') . '<span class="sub">' . e($p['description'] ?: '') . '</span></td><td>' . e(plan_period((int)$p['days'])) . '</td><td>' . e(money($p['price'])) . '</td><td>' . e(money($p['price'] / max(1, (int)$p['days']))) . '</td><td class="num">' . ((int)$p['docs_per_day'] ?: (int)setting('pass_daily_docs', 10) . ' <span class="muted">(default)</span>') . '</td><td class="num">' . num($p['sold']) . '</td><td>' . ((int)$p['active'] ? status_badge('active') : status_badge('hidden')) . '</td><td class="actions">'
           . '<a class="btn-classic btn-sm" href="?tab=plans&id=' . (int)$p['id'] . '">EDIT</a>'
           . ($canManage ? '<form method="post" style="display:inline;" onsubmit="return confirm(\'Delete this plan? (Plans with subscribers are switched off instead.)\')">' . csrf_field() . '<input type="hidden" name="do" value="plan_delete"><input type="hidden" name="id" value="' . (int)$p['id'] . '"><button class="btn-classic btn-sm danger" type="submit">DELETE</button></form>' : '') . '</td></tr>';
    }
    if (!$rows) { echo '<tr><td colspan="9" class="empty-cell">No plans yet.</td></tr>'; } ?>
    </tbody></table></div>
    <?php if ($canManage) { ?>
    <div class="section-title" style="margin-top:18px;"><?= $edit ? '✏️ EDIT PLAN: ' . e(strtoupper($edit['name'])) : '➕ NEW PLAN' ?></div>
    <form method="post" class="pd-form"><?= csrf_field() ?><input type="hidden" name="do" value="plan_save"><input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
        <div class="form-grid">
            <div class="frow"><label>Name</label><input type="text" name="name" maxlength="100" required value="<?= e($edit['name'] ?? '') ?>" placeholder="e.g. Monthly"></div>
            <div class="frow"><label>Period (days)</label><input type="number" name="days" min="1" max="3650" required value="<?= (int)($edit['days'] ?? 30) ?>"><span class="help">1 = day, 7 = week, 30 = month, 90 = term, 365 = year</span></div>
            <div class="frow"><label>Price (<?= e(setting('currency', 'KES')) ?>)</label><input type="number" name="price" min="1" step="0.01" required value="<?= e($edit['price'] ?? '') ?>"></div>
            <div class="frow"><label>Documents per day</label><input type="number" name="docs_per_day" min="0" max="1000" value="<?= (int)($edit['docs_per_day'] ?? 0) ?>"><span class="help">0 = the default (<?= (int)setting('pass_daily_docs', 10) ?>, Settings → Sales &amp; access)</span></div>
            <div class="frow"><label>Badge</label><input type="text" name="badge" maxlength="40" value="<?= e($edit['badge'] ?? '') ?>" placeholder="e.g. Most popular, Best value"></div>
            <div class="frow"><label>Display order</label><input type="number" name="sort_order" value="<?= (int)($edit['sort_order'] ?? (count($rows) + 1) * 10) ?>"></div>
        </div>
        <div class="frow"><label>Short description</label><input type="text" name="description" maxlength="255" value="<?= e($edit['description'] ?? '') ?>" placeholder="Who is this plan for?"></div>
        <div class="frow"><label>Extra features <span class="muted">(one per line, shown with ✔)</span></label><textarea name="features" rows="3" maxlength="2000"><?= e($edit['features'] ?? '') ?></textarea></div>
        <label class="chk"><input type="checkbox" name="active" value="1" <?= !$edit || (int)$edit['active'] ? 'checked' : '' ?>><span>Show this plan to customers</span></label>
        <div class="form-actions"><button class="btn-classic success" type="submit">💾 SAVE PLAN</button><?= $edit ? '<a class="btn-classic" href="?tab=plans">CANCEL</a>' : '' ?></div>
        <p class="help">Changing a price only affects new payments. Existing subscribers keep their period.</p>
    </form>
    <?php } ?>
<?php } ?>
</div></div>
<?php include __DIR__ . '/../includes/admin_footer.php'; ?>
