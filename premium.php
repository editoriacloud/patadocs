<?php
/**
 * PATADOCS — Subscription plans: pay with M-Pesa for a period of unlimited access to premium documents
 * (fair use: a number of documents a day per plan). Plans: Admin → Subscriptions → Plans.
 * No automatic charges: M-Pesa cannot be pulled from a customer, so renewal is one tap (with reminders), and a
 * renewal made before the end continues from the end date.
 */
require __DIR__ . '/includes/init.php';

$plans = pass_plans();
if (!$plans) { abort_page(404, 'Not available', 'Subscriptions are not available right now. You can still buy any document on its own.', [['🔍 BROWSE DOCUMENTS', page_url('search')], ['🏠 HOME', url('')]]); }
$active = subscription_current();
$activePlan = $active && $active['plan_id'] ? plan_get((int)$active['plan_id']) : null;
$paidDocs = (int)db_val("SELECT COUNT(*) FROM documents WHERE status = 'published' AND is_free = 0 AND price > 0");
$avg = (float)db_val("SELECT COALESCE(AVG(price), 0) FROM documents WHERE status = 'published' AND is_free = 0 AND price > 0");
$site = setting('site_name', 'PATADOCS');
$cheapestDaily = min(array_map(function ($p) { return $p['price'] / max(1, $p['days']); }, $plans));
$hasBadge = (bool)array_filter($plans, function ($p) { return $p['badge'] !== ''; });
$schema = ['@context' => 'https://schema.org', '@type' => 'Product', 'name' => $site . ' Premium subscription', 'description' => 'Unlimited access to premium documents on ' . $site . '.',
    'offers' => array_values(array_map(function ($p) { return ['@type' => 'Offer', 'name' => $p['name'], 'price' => number_format($p['price'], 2, '.', ''), 'priceCurrency' => setting('currency', 'KES'), 'url' => page_url('premium')]; }, $plans))];
$meta = ['title' => 'Plans & Pricing — Premium subscription', 'nav' => 'premium', 'canonical' => page_url('premium'), 'payment_widget' => true, 'schema' => [$schema],
    'description' => 'Every premium document on ' . $site . ' with one M-Pesa payment: daily, weekly, monthly and termly plans. No automatic charges — renew in one tap.'];
include __DIR__ . '/includes/header.php';
?>
<section class="page-section active" id="page-premium">
    <div class="panel"><div class="panel-header green">🎟️ PLANS &amp; PRICING</div>
    <div class="panel-body">
        <div class="hero-center" style="text-align:center; max-width:780px; margin:0 auto 18px;">
            <h1 class="hero-title" style="margin-bottom:8px;">Every premium document. One M-Pesa payment.</h1>
            <p class="desc-text">Unlock <?= $paidDocs ? '<strong>' . num($paidDocs) . ' premium documents</strong>' : 'all premium documents' ?> — schemes of work, exams, notes, business plans, templates — from <strong><?= e(money($cheapestDaily)) ?> a day</strong>.
                <strong>No automatic charges.</strong> We remind you before your plan ends; renew in one tap.</p>
        </div>
        <?php if ($active) { ?>
            <div class="alert alert-success">✅ Your subscription is active: <strong><?= e($activePlan['name'] ?? $active['item_title']) ?></strong> — <?= e(pass_label($active)) ?>.
                Buying any plan now <strong>adds its days after <?= e(fmt_date($active['access_until'])) ?></strong>. <?= accounts_enabled() ? '<a href="' . e(page_url('account')) . '#subscription">Manage my subscription</a>' : '' ?></div>
        <?php } elseif (accounts_enabled() && !user_current()) { ?>
            <p class="help" style="text-align:center;">Have a subscription already? <a href="<?= e(page_url('account', 'next=' . rawurlencode(parse_url(page_url('premium'), PHP_URL_PATH) ?: ''))) ?>">Sign in</a> or <a href="<?= e(page_url('recover')) ?>">recover it with your M-Pesa code</a>.</p>
        <?php } ?>
        <div class="pass-grid">
            <?php $i = 0; foreach ($plans as $p) { $i++; $best = $hasBadge ? $p['badge'] !== '' : $i === min(2, count($plans)); $perDay = $p['price'] / max(1, $p['days']); ?>
                <div class="pass-card<?= $best ? ' best' : '' ?><?= $activePlan && $activePlan['id'] === $p['id'] ? ' current' : '' ?>">
                    <?php if ($best) { echo '<div class="pass-ribbon">' . e(strtoupper($p['badge'] ?: 'Most popular')) . '</div>'; } ?>
                    <div class="pass-name"><?= e($p['name']) ?></div>
                    <div class="pass-price"><?= e(money($p['price'])) ?></div>
                    <div class="pass-days"><?= e(plan_period($p['days'])) ?><?= $p['days'] > 1 ? ' · ' . e(money($perDay)) . '/day' : '' ?></div>
                    <?php if ($p['description'] !== '') { echo '<p class="help" style="min-height:2.4em;">' . e($p['description']) . '</p>'; } ?>
                    <ul class="pass-list">
                        <li>✔ All premium documents</li>
                        <li>✔ Up to <?= (int)$p['docs_per_day'] ?> documents a day</li>
                        <li>✔ Download + read online</li>
                        <?php foreach ($p['features'] as $feat) { echo '<li>✔ ' . e($feat) . '</li>'; } ?>
                        <?php if ($avg > 0) { $n = max(1, (int)ceil($p['price'] / $avg)); echo '<li>✔ Pays for itself after ' . $n . ' document' . ($n > 1 ? 's' : '') . '</li>'; } ?>
                        <li>✔ No automatic charges</li>
                    </ul>
                    <form method="post" action="<?= e(url('payment.php?pass=' . $p['id'])) ?>"><?= csrf_field() ?>
                        <button type="submit" class="btn-classic <?= $best ? 'success' : 'primary' ?> block" data-pay-type="pass" data-pay-id="<?= (int)$p['id'] ?>"><?= $active ? 'ADD ' . e(strtoupper(plan_period($p['days']))) : 'GET ' . e(strtoupper($p['name'])) ?></button>
                        <div class="pay-msg help" role="status" aria-live="polite"></div>
                    </form>
                </div>
            <?php } ?>
        </div>

        <div class="section-title" style="margin-top:22px;">COMPARE</div>
        <div class="gv-wrap"><table class="gv-table compact compare-table"><thead><tr><th></th><th>Buy one document</th><th>Subscription</th></tr></thead><tbody>
            <tr><td>Price</td><td><?= $avg > 0 ? 'about ' . e(money($avg)) . ' each' : 'per document' ?></td><td>from <?= e(money(min(array_column($plans, 'price')))) ?></td></tr>
            <tr><td>Documents</td><td>the one you bought</td><td>every premium document</td></tr>
            <tr><td>Keep access</td><td>for ever (My Library)</td><td>while your plan lasts</td></tr>
            <tr><td>Automatic charges</td><td>never</td><td>never</td></tr>
        </tbody></table></div>

        <div class="section-title" style="margin-top:22px;">HOW SUBSCRIPTIONS WORK</div>
        <div class="faq">
            <details open><summary>How do I use my subscription?</summary><p>Pay with M-Pesa on this page. Then open any premium document and press <strong>“Download with my subscription”</strong>. It is saved in <a href="<?= e(page_url('library')) ?>">My Library</a> on this device<?= accounts_enabled() ? ' — and, when you <a href="' . e(page_url('account')) . '">sign in</a>, on every device' : '' ?>.</p></details>
            <details><summary>Will I be charged again automatically?</summary><p>No. M-Pesa payments cannot be pulled from your account. Before your plan ends we send a reminder (if we have your e-mail) and you can renew in one tap from <?= accounts_enabled() ? '<a href="' . e(page_url('account')) . '">My Account</a>' : 'this page' ?>.</p></details>
            <details><summary>What if I renew before my plan ends?</summary><p>You lose nothing: the new period starts when the current one ends.</p></details>
            <details><summary>Can I switch to a longer plan?</summary><p>Yes — buy the plan you want at any time. Its days are added after your current end date.</p></details>
            <details><summary>I changed my phone or browser — how do I get my subscription back?</summary><p><?= accounts_enabled() ? '<a href="' . e(page_url('account')) . '">Sign in</a>, or open ' : 'Open ' ?><a href="<?= e(page_url('recover')) ?>">Recover purchase</a> and paste your M-Pesa SMS.</p></details>
            <details><summary>Is there a limit?</summary><p>Fair use: each plan includes a number of different documents a day (shown on the plan), so a subscription is for you and your own work — not for reselling.</p></details>
            <details><summary>Do documents I download stay mine?</summary><p>Yes. Files you have downloaded are yours to keep on your device. After the plan ends you need a new plan, or to buy a document, to download it again.</p></details>
        </div>
    </div></div>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
