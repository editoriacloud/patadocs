<?php
/**
 * PATADOCS — customer account (optional).
 * Signed out: sign in with an e-mail link (no password), with e-mail/phone + password, or create an account.
 * Signed in: subscription management (status, usage today, renew / change plan, reminders), billing history,
 * purchases on every device, add a purchase by M-Pesa code, profile and password, sign out everywhere.
 */
require __DIR__ . '/includes/init.php';

if (!accounts_enabled()) { redirect(page_url('library')); }
$error = ''; $notice = ''; $tab = get_str('tab', 10) ?: 'link';
$next = user_safe_next(get_str('next', 300) ?: post_str('next', 300));

// ---- E-mail sign-in link ---------------------------------------------------------------------------------------
if (($raw = get_str('login', 100)) !== '') {
    if (user_login_with_link($raw)) {
        flash('success', 'You are signed in. Your purchases and subscription are now available on this device.');
        redirect($next !== '' ? $next : page_url('account'), 303);
    }
    $error = 'This sign-in link has expired or was already used. Request a new one below.';
}

if (is_post()) {
    csrf_check();
    $act = post_str('action', 20);
    $u = user_current();
    if (!$u) {
        if ($act === 'link') {
            $r = user_send_login_link(post_str('email', 190), $next);
            if ($r['ok']) { $notice = $r['message']; } else { $error = $r['message']; }
            $tab = 'link';
        } elseif ($act === 'login') {
            $r = user_password_login(post_str('ident', 190), (string)($_POST['password'] ?? ''));
            if ($r['ok']) { user_login_start($r['user'], !empty($_POST['remember'])); flash('success', 'Welcome back!'); redirect($next !== '' ? $next : page_url('account'), 303); }
            $error = $r['message']; $tab = 'password';
        } elseif ($act === 'register') {
            if (!rate_limit('uregister:' . client_ip(), 6, 3600)) { $error = 'Too many new accounts from this network. Please try again later.'; }
            else {
                $r = user_register(post_str('name', 120), post_str('email', 190), post_str('phone', 20), (string)($_POST['password'] ?? ''));
                if ($r['ok']) {
                    user_login_start($r['user'], true);
                    if (!empty($r['user']['email'])) { user_send_login_link((string)$r['user']['email']); }   // also verifies the address
                    flash('success', 'Your account is ready. Everything you bought on this device is now in it.' . (!empty($r['user']['email']) ? ' We e-mailed you a link to confirm your address.' : ''));
                    redirect($next !== '' ? $next : page_url('account'), 303);
                }
                $error = $r['message'];
            }
            $tab = 'register';
        }
    } else {
        if ($act === 'logout' || $act === 'logout_all') {
            user_logout($act === 'logout_all');
            flash('success', $act === 'logout_all' ? 'Signed out on all devices.' : 'Signed out. Purchases made on this device stay in My Library.');
            redirect(page_url('account'), 303);
        } elseif ($act === 'reminders') {
            db_exec('UPDATE users SET remind_renewal = ? WHERE id = ?', [post_int('on') ? 1 : 0, $u['id']]);
            flash('success', post_int('on') ? 'Renewal reminders are on.' : 'Renewal reminders are off.');
            redirect(page_url('account') . '#subscription', 303);
        } elseif ($act === 'profile') {
            $name = mb_substr(trim(post_str('name', 120)), 0, 120);
            $email = mb_strtolower(trim(post_str('email', 190))); $rawPhone = trim(post_str('phone', 20)); $phone = $rawPhone !== '' ? normalize_phone($rawPhone) : '';
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { $error = 'That e-mail address does not look right.'; }
            elseif ($rawPhone !== '' && $phone === '') { $error = 'Enter a valid phone number, e.g. 0712 345 678.'; }
            elseif ($email === '' && $phone === '') { $error = 'Keep at least an e-mail address or a phone number.'; }
            elseif ($email !== '' && db_val('SELECT id FROM users WHERE email = ? AND id <> ?', [$email, $u['id']])) { $error = 'Another account uses this e-mail address.'; }
            elseif ($phone !== '' && db_val('SELECT id FROM users WHERE phone = ? AND id <> ?', [$phone, $u['id']])) { $error = 'Another account uses this phone number.'; }
            else {
                $changed = $email !== (string)$u['email'];
                db_exec('UPDATE users SET name = ?, email = ?, phone = ?, email_verified = IF(?, 0, email_verified) WHERE id = ?', [$name ?: null, $email ?: null, $phone ?: null, $changed ? 1 : 0, $u['id']]);
                if ($changed && $email !== '') { user_send_login_link($email); }
                flash('success', 'Profile saved.' . ($changed && $email !== '' ? ' We sent a confirmation link to ' . $email . '.' : ''));
                redirect(page_url('account') . '#profile', 303);
            }
        } elseif ($act === 'password') {
            $new = (string)($_POST['new_password'] ?? '');
            if ($u['password_hash'] && !password_verify((string)($_POST['current_password'] ?? ''), (string)$u['password_hash'])) { $error = 'Your current password is not correct.'; }
            elseif (strlen($new) < 8) { $error = 'Choose a password of at least 8 characters.'; }
            else {
                db_exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $u['id']]);
                user_end_other_sessions((int)$u['id']);                    // other devices must sign in again
                $_SESSION['user_since'] = time() + 1;
                user_cookie_set(PD_REMEMBER_COOKIE, user_token_create((int)$u['id'], 'remember', 86400 * 180), 86400 * 180);
                flash('success', 'Password saved. Other devices were signed out.');
                redirect(page_url('account') . '#profile', 303);
            }
        }
    }
}

$u = user_current();
$meta = ['title' => $u ? 'My Account' : 'Sign in', 'robots' => 'noindex,nofollow', 'nav' => 'account', 'canonical' => page_url('account'), 'payment_widget' => (bool)$u,
    'description' => 'Sign in to see your purchased documents and manage your subscription on any device.'];
include __DIR__ . '/includes/header.php';

if (!$u) { ?>
<section class="page-section active" id="page-account">
    <div class="panel"><div class="panel-header">👤 SIGN IN TO YOUR LIBRARY</div>
    <div class="panel-body">
        <?php if ($error) { echo '<div class="alert alert-error">' . e($error) . '</div>'; } ?>
        <?php if ($notice) { echo '<div class="alert alert-success">📧 ' . e($notice) . '</div>'; } ?>
        <div class="account-grid">
            <div>
                <p class="desc-text" style="margin-bottom:12px;"><strong>An account is optional.</strong> You can always buy with M-Pesa without one. Signing in keeps your documents and subscription on <strong>every phone and computer</strong> — and you never lose a purchase again.</p>
                <div class="tabs" data-scope="#acctTabs">
                    <button type="button" class="tab<?= $tab === 'link' ? ' active' : '' ?>" data-tab="acc-link">📧 E-mail link</button>
                    <button type="button" class="tab<?= $tab === 'password' ? ' active' : '' ?>" data-tab="acc-pw">🔑 Password</button>
                    <button type="button" class="tab<?= $tab === 'register' ? ' active' : '' ?>" data-tab="acc-reg">✨ Create account</button>
                </div>
                <div id="acctTabs">
                    <div class="tab-pane<?= $tab === 'link' ? ' active' : '' ?>" id="acc-link">
                        <form class="pd-form" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="link"><input type="hidden" name="next" value="<?= e($next) ?>">
                            <div class="frow"><label for="aEmail">Your e-mail address</label><input type="email" id="aEmail" name="email" maxlength="190" required autocomplete="email" placeholder="you@example.com"><span class="help">No password needed: we e-mail you a link that signs you in. New here? The link creates your account.</span></div>
                            <div class="form-actions"><button type="submit" class="btn-classic primary">📧 E-MAIL ME A SIGN-IN LINK</button></div>
                        </form>
                    </div>
                    <div class="tab-pane<?= $tab === 'password' ? ' active' : '' ?>" id="acc-pw">
                        <form class="pd-form" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="login"><input type="hidden" name="next" value="<?= e($next) ?>">
                            <div class="frow"><label for="aIdent">E-mail or phone number</label><input type="text" id="aIdent" name="ident" maxlength="190" required autocomplete="username"></div>
                            <div class="frow"><label for="aPw">Password</label><input type="password" id="aPw" name="password" required autocomplete="current-password"></div>
                            <label class="chk"><input type="checkbox" name="remember" value="1" checked><span>Keep me signed in on this device</span></label>
                            <div class="form-actions"><button type="submit" class="btn-classic primary">🔑 SIGN IN</button></div>
                            <p class="help">Forgot your password? Use the <strong>E-mail link</strong> tab, then set a new password in your account.</p>
                        </form>
                    </div>
                    <div class="tab-pane<?= $tab === 'register' ? ' active' : '' ?>" id="acc-reg">
                        <form class="pd-form" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="register"><input type="hidden" name="next" value="<?= e($next) ?>">
                            <div class="frow"><label for="rName">Your name <span class="muted">(optional)</span></label><input type="text" id="rName" name="name" maxlength="120" autocomplete="name"></div>
                            <div class="form-grid">
                                <div class="frow"><label for="rEmail">E-mail</label><input type="email" id="rEmail" name="email" maxlength="190" autocomplete="email" placeholder="recommended"></div>
                                <div class="frow"><label for="rPhone">Phone</label><input type="tel" id="rPhone" name="phone" maxlength="20" autocomplete="tel" placeholder="07XX XXX XXX"></div>
                            </div>
                            <div class="frow"><label for="rPw">Password</label><input type="password" id="rPw" name="password" minlength="8" required autocomplete="new-password"><span class="help">At least 8 characters. Give an e-mail too, so you can always get back in with a sign-in link.</span></div>
                            <div class="form-actions"><button type="submit" class="btn-classic success">✨ CREATE MY ACCOUNT</button></div>
                        </form>
                    </div>
                </div>
            </div>
            <aside class="account-why">
                <div class="section-title">WHY SIGN IN?</div>
                <ul class="trust-list">
                    <li>📱 Your documents on every device</li>
                    <li>🎟️ Manage your subscription and renew in one tap</li>
                    <li>🔔 A reminder before your subscription ends</li>
                    <li>🧾 Billing history and receipts</li>
                    <li>🛟 Never lose a purchase — even with a new phone</li>
                </ul>
                <p class="help">Bought without an account? Sign in on the same phone and those purchases join your account automatically. Lost them? <a href="<?= e(page_url('recover')) ?>">Recover with your M-Pesa code</a>.</p>
            </aside>
        </div>
    </div></div>
</section>
<?php include __DIR__ . '/includes/footer.php'; exit; }

// ======================================== SIGNED IN ========================================
$orders = user_orders((int)$u['id']);
foreach ($orders as $i => $o) { if ($o['status'] === 'pending' && strtotime((string)$o['created_at']) > time() - 86400) { $orders[$i] = order_refresh($o); } }
$sub = subscription_current();
$plans = pass_plans();
$subPlan = $sub && $sub['plan_id'] ? plan_get((int)$sub['plan_id']) : null;
$usedToday = $sub ? (int)db_val('SELECT COUNT(DISTINCT document_id) FROM download_logs WHERE order_id = ? AND created_at > (NOW() - INTERVAL 1 DAY)', [$sub['id']]) : 0;
$perDay = $sub ? order_docs_per_day($sub) : 0;
$purchases = array_values(array_filter($orders, function ($o) { return $o['status'] === 'paid' && !order_is_pass($o); }));
$docCount = 0; foreach ($purchases as $o) { $docCount += $o['collection_id'] ? (int)db_val('SELECT COUNT(*) FROM collection_documents WHERE collection_id = ?', [$o['collection_id']]) : 1; }
$spent = array_sum(array_map(function ($o) { return $o['status'] === 'paid' ? (float)$o['amount'] : 0; }, $orders));
$lastSub = null; foreach ($orders as $o) { if (order_is_pass($o) && $o['status'] === 'paid') { $lastSub = $o; break; } }
$renewPlan = $subPlan ?: ($lastSub && $lastSub['plan_id'] ? plan_get((int)$lastSub['plan_id']) : null);
if ($renewPlan && empty($renewPlan['active'])) { $renewPlan = null; }
?>
<section class="page-section active" id="page-account">
    <div class="panel"><div class="panel-header">👤 MY ACCOUNT</div>
    <div class="panel-body">
        <?php if ($error) { echo '<div class="alert alert-error">' . e($error) . '</div>'; } ?>
        <div class="account-head">
            <div><div class="account-hello">Hello, <?= e(user_display($u)) ?> 👋</div>
                <div class="muted small"><?= e(trim(($u['email'] ?: '') . ($u['email'] && $u['phone'] ? ' · ' : '') . ($u['phone'] ? '0' . substr((string)$u['phone'], 3) : ''))) ?><?= $u['email'] && !(int)$u['email_verified'] ? ' · <span class="badge b-orange">e-mail not confirmed</span>' : '' ?></div></div>
            <form method="post" style="margin-left:auto;"><?= csrf_field() ?><input type="hidden" name="action" value="logout"><button class="btn-classic btn-sm" type="submit">SIGN OUT</button></form>
        </div>
        <div class="account-stats">
            <a href="<?= e(page_url('library')) ?>"><strong><?= num($docCount) ?></strong><span>documents owned</span></a>
            <a href="#subscription"><strong><?= $sub ? '🟢' : '⚪' ?></strong><span><?= $sub ? 'subscription active' : 'no subscription' ?></span></a>
            <a href="#billing"><strong><?= e(money($spent)) ?></strong><span>paid in total</span></a>
        </div>
        <div class="form-actions" style="margin:4px 0 18px;"><a class="btn-classic success" href="<?= e(page_url('library')) ?>">📚 OPEN MY LIBRARY</a><a class="btn-classic" href="<?= e(page_url('search')) ?>">🔍 BROWSE DOCUMENTS</a></div>

        <!-- ===== SUBSCRIPTION ===== -->
        <div class="section-title" id="subscription">🎟️ MY SUBSCRIPTION</div>
        <?php if ($sub) {
            $start = strtotime((string)$sub['paid_at']); $end = strtotime((string)$sub['access_until']);
            $pct = $end > $start ? max(2, min(100, (int)round(100 * ($end - time()) / ($end - $start)))) : 100;
            $left = $end - time(); ?>
            <div class="sub-card active">
                <div class="sub-top"><div><div class="sub-name"><?= e($subPlan['name'] ?? $sub['item_title']) ?></div><div class="muted small">Started <?= e(fmt_date($sub['paid_at'])) ?> · invoice <?= e(order_ref($sub)) ?></div></div>
                    <span class="badge b-green">ACTIVE</span></div>
                <div class="sub-left"><?= $left > 86400 ? (int)floor($left / 86400) . ' days left' : 'Ends today' ?> — until <strong><?= e(fmt_date($sub['access_until'], true)) ?></strong></div>
                <div class="sub-bar"><span style="width:<?= $pct ?>%"></span></div>
                <div class="doc-facts"><span>📄 Today: <?= $usedToday ?> / <?= $perDay ?> documents</span><span>⬇ Download + 📖 read online</span><span>🔁 No automatic charges</span></div>
                <div class="form-actions">
                    <?php if ($renewPlan) { ?><form method="post" action="<?= e(url('payment.php?pass=' . $renewPlan['id'])) ?>"><?= csrf_field() ?><button type="submit" class="btn-classic success" data-pay-type="pass" data-pay-id="<?= (int)$renewPlan['id'] ?>">🔁 RENEW — +<?= e(plan_period($renewPlan['days'])) ?> FOR <?= e(money($renewPlan['price'])) ?></button><div class="pay-msg help" role="status" aria-live="polite"></div></form><?php } ?>
                    <a class="btn-classic" href="<?= e(page_url('premium')) ?>">⇅ CHANGE / ADD TIME</a>
                </div>
                <p class="help">Renewing now never wastes a day: the new period starts when this one ends (<?= e(fmt_date($sub['access_until'])) ?>).</p>
            </div>
        <?php } else { ?>
            <div class="sub-card">
                <?php if ($lastSub) { echo '<p class="desc-text">Your last subscription (<strong>' . e($lastSub['item_title']) . '</strong>) ended on ' . e(fmt_date($lastSub['access_until'])) . '.</p>'; }
                      else { echo '<p class="desc-text">With a subscription you can download <strong>every premium document</strong> for as long as it lasts — one M-Pesa payment, no automatic charges.</p>'; } ?>
                <div class="form-actions">
                    <?php if ($renewPlan) { ?><form method="post" action="<?= e(url('payment.php?pass=' . $renewPlan['id'])) ?>"><?= csrf_field() ?><button type="submit" class="btn-classic success" data-pay-type="pass" data-pay-id="<?= (int)$renewPlan['id'] ?>">🔁 RESTART <?= e(strtoupper($renewPlan['name'])) ?> — <?= e(money($renewPlan['price'])) ?></button><div class="pay-msg help" role="status" aria-live="polite"></div></form><?php } ?>
                    <?php if ($plans) { ?><a class="btn-classic primary" href="<?= e(page_url('premium')) ?>">🎟️ SEE PLANS</a><?php } ?>
                </div>
            </div>
        <?php } ?>
        <form method="post" class="sub-remind"><?= csrf_field() ?><input type="hidden" name="action" value="reminders"><input type="hidden" name="on" value="<?= (int)$u['remind_renewal'] ? 0 : 1 ?>">
            🔔 Renewal reminders by e-mail are <strong><?= (int)$u['remind_renewal'] ? 'ON' : 'OFF' ?></strong> <?= $u['email'] ? '' : '<span class="muted">(add an e-mail address below to receive them)</span>' ?>
            <button type="submit" class="btn-classic btn-sm"><?= (int)$u['remind_renewal'] ? 'TURN OFF' : 'TURN ON' ?></button>
        </form>

        <!-- ===== BILLING ===== -->
        <div class="section-title" id="billing" style="margin-top:22px;">🧾 BILLING HISTORY</div>
        <?php if ($orders) { ?>
            <div class="gv-wrap"><table class="gv-table compact"><thead><tr><th>Date</th><th>Item</th><th>Amount</th><th>Status</th><th>M-Pesa / invoice</th><th></th></tr></thead><tbody>
            <?php foreach ($orders as $o) {
                $st = $o['status'] === 'paid' ? (order_is_pass($o) ? (order_access_active($o) ? '<span class="badge b-green">active</span>' : '<span class="badge">ended</span>') : '<span class="badge b-green">paid</span>') : '<span class="badge b-orange">' . e($o['status']) . '</span>';
                echo '<tr><td class="nowrap">' . e(fmt_date($o['paid_at'] ?: $o['created_at'])) . '</td><td>' . e($o['item_title']) . (order_is_pass($o) ? '<span class="sub">subscription · ' . e(plan_period((int)$o['pass_days'])) . ($o['access_until'] ? ' · until ' . e(fmt_date($o['access_until'])) : '') . '</span>' : '') . '</td><td class="nowrap">' . e(money($o['amount'])) . '</td><td>' . $st . '</td><td class="mono small">' . e($o['mpesa_receipt'] ?: order_ref($o)) . '</td><td>'
                   . ($o['status'] === 'paid' ? '<a class="btn-classic btn-sm" href="' . e(order_page_url($o)) . '">OPEN</a>' : ($o['status'] === 'pending' ? '<a class="btn-classic btn-sm warning" href="' . e(url('payment.php?' . order_qs($o))) . '">CHECK</a>' : '')) . '</td></tr>';
            } ?>
            </tbody></table></div>
        <?php } else { echo '<p class="help">No payments yet.</p>'; } ?>

        <!-- ===== ADD A PURCHASE ===== -->
        <div class="section-title" style="margin-top:22px;">➕ ADD A PURCHASE TO MY ACCOUNT</div>
        <form class="pd-form inline-form" method="post" action="<?= e(page_url('recover')) ?>"><?= csrf_field() ?>
            <input type="text" name="q" maxlength="400" placeholder="M-Pesa code (e.g. SGH7X1YZ2A) or paste the M-Pesa SMS" style="text-transform:uppercase;" required>
            <button type="submit" class="btn-classic primary">➕ ADD</button>
        </form>
        <p class="help">Bought on another phone, or before you had an account? Enter the M-Pesa code — the purchase joins your account.</p>

        <!-- ===== PROFILE ===== -->
        <div class="section-title" id="profile" style="margin-top:22px;">⚙️ PROFILE &amp; SECURITY</div>
        <div class="account-grid">
            <form class="pd-form" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="profile">
                <div class="frow"><label for="pName">Name</label><input type="text" id="pName" name="name" maxlength="120" value="<?= e($u['name']) ?>"></div>
                <div class="frow"><label for="pEmail">E-mail</label><input type="email" id="pEmail" name="email" maxlength="190" value="<?= e($u['email']) ?>"></div>
                <div class="frow"><label for="pPhone">Phone</label><input type="tel" id="pPhone" name="phone" maxlength="20" value="<?= e($u['phone'] ? '0' . substr((string)$u['phone'], 3) : '') ?>"></div>
                <div class="form-actions"><button class="btn-classic primary" type="submit">SAVE PROFILE</button></div>
            </form>
            <div>
                <form class="pd-form" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="password">
                    <?php if ($u['password_hash']) { ?><div class="frow"><label for="pCur">Current password</label><input type="password" id="pCur" name="current_password" autocomplete="current-password"></div><?php } else { echo '<p class="help">You sign in with e-mail links. Add a password to also sign in with your e-mail or phone.</p>'; } ?>
                    <div class="frow"><label for="pNew"><?= $u['password_hash'] ? 'New password' : 'Password' ?></label><input type="password" id="pNew" name="new_password" minlength="8" autocomplete="new-password"></div>
                    <div class="form-actions"><button class="btn-classic" type="submit"><?= $u['password_hash'] ? 'CHANGE PASSWORD' : 'SET PASSWORD' ?></button></div>
                </form>
                <form method="post" style="margin-top:10px;"><?= csrf_field() ?><input type="hidden" name="action" value="logout_all"><button class="btn-classic btn-sm danger" type="submit">SIGN OUT ON ALL DEVICES</button></form>
            </div>
        </div>
    </div></div>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
