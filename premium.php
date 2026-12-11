<?php
/**
 * PATADOCS — All-Access Pass: pay once with M-Pesa for N days of every paid document (fair use: K documents a day).
 * Never renews and never charges again — the opposite of the subscription traps people complain about elsewhere.
 * Plans: Admin → Settings → Sales & access.
 */
require __DIR__ . '/includes/init.php';

$plans = pass_plans();
if (!$plans) { abort_page(404, 'Not available', 'The All-Access Pass is not available right now. You can still buy any document on its own.', [['🔍 BROWSE DOCUMENTS', page_url('search')], ['🏠 HOME', url('')]]); }
$active = library_active_pass();
$paidDocs = (int)db_val("SELECT COUNT(*) FROM documents WHERE status = 'published' AND is_free = 0 AND price > 0");
$avg = (float)db_val("SELECT COALESCE(AVG(price), 0) FROM documents WHERE status = 'published' AND is_free = 0 AND price > 0");
$perDay = (int)setting('pass_daily_docs', 10);
$site = setting('site_name', 'PATADOCS');
$meta = ['title' => 'All-Access Pass — every premium document', 'nav' => 'premium', 'canonical' => page_url('premium'), 'payment_widget' => true,
    'description' => 'Get every premium document on ' . $site . ' for one M-Pesa payment. Day, week and month passes. No subscription, no auto-renewal.'];
include __DIR__ . '/includes/header.php';
?>
<section class="page-section active" id="page-premium">
    <div class="panel"><div class="panel-header green">🎟️ ALL-ACCESS PASS</div>
    <div class="panel-body">
        <div class="hero-center" style="text-align:center; max-width:760px; margin:0 auto 18px;">
            <h1 class="hero-title" style="margin-bottom:8px;">Every premium document. One M-Pesa payment.</h1>
            <p class="desc-text">Unlock <?= $paidDocs ? '<strong>' . num($paidDocs) . ' premium documents</strong>' : 'all premium documents' ?> — schemes of work, exams, notes, business plans, templates — for as long as your pass lasts.
                <strong>No subscription. Nothing renews. Nothing is ever charged again.</strong></p>
        </div>
        <?php if ($active) { echo '<div class="alert alert-success">✅ You already have an active pass on this device: ' . e(pass_label($active)) . '. <a href="' . e(page_url('search')) . '">Browse documents</a>.</div>'; } ?>
        <div class="pass-grid">
            <?php $i = 0; foreach ($plans as $p) { $i++; $best = $i === min(2, count($plans)); ?>
                <div class="pass-card<?= $best ? ' best' : '' ?>">
                    <?php if ($best) { echo '<div class="pass-ribbon">MOST POPULAR</div>'; } ?>
                    <div class="pass-name"><?= e($p['name']) ?></div>
                    <div class="pass-price"><?= e(money($p['price'])) ?></div>
                    <div class="pass-days"><?= (int)$p['days'] ?> day<?= $p['days'] === 1 ? '' : 's' ?> of access</div>
                    <ul class="pass-list">
                        <li>✔ All premium documents</li>
                        <li>✔ Up to <?= $perDay ?> documents a day</li>
                        <li>✔ Download + read online</li>
                        <?php if ($avg > 0) { echo '<li>✔ Pays for itself after ' . max(1, (int)ceil($p['price'] / $avg)) . ' document' . ((int)ceil($p['price'] / $avg) > 1 ? 's' : '') . '</li>'; } ?>
                        <li>✔ Ends by itself — no renewal</li>
                    </ul>
                    <form method="post" action="<?= e(url('payment.php?pass=' . $p['days'])) ?>"><?= csrf_field() ?>
                        <button type="submit" class="btn-classic <?= $best ? 'success' : 'primary' ?> block" data-pay-type="pass" data-pay-id="<?= (int)$p['days'] ?>">GET <?= e(strtoupper($p['name'])) ?></button>
                        <div class="pay-msg help" role="status" aria-live="polite"></div>
                    </form>
                </div>
            <?php } ?>
        </div>
        <div class="section-title" style="margin-top:22px;">HOW THE PASS WORKS</div>
        <div class="faq">
            <details open><summary>How do I use my pass?</summary><p>Pay with M-Pesa on this page. Then open any premium document and press <strong>“Download with my pass”</strong>. Your pass is remembered on this device in <a href="<?= e(page_url('library')) ?>">My Library</a>.</p></details>
            <details><summary>Will I be charged again automatically?</summary><p>No. M-Pesa payments cannot be pulled from your account, and the pass simply ends after its days. Buy another one only if you want to.</p></details>
            <details><summary>I changed my phone or browser — how do I get my pass back?</summary><p>Open <a href="<?= e(page_url('recover')) ?>">Recover purchase</a> and enter the M-Pesa code from your payment SMS.</p></details>
            <details><summary>Is there a limit?</summary><p>Fair use: up to <?= $perDay ?> different documents a day, so a pass is for you and your own work — not for reselling.</p></details>
            <details><summary>Do documents I download during my pass stay mine?</summary><p>Yes. Files you have downloaded are yours to keep on your device. After the pass ends you need a new pass, or to buy a document, to download it again.</p></details>
        </div>
    </div></div>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
