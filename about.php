<?php
/** PATADOCS — About page. The introduction is editable in Admin → Settings → General; the rest explains how the site works. */
require __DIR__ . '/includes/init.php';
$site = setting('site_name', 'PATADOCS');
$st = site_stats();
$cats = featured_categories(8);
$meta = [
    'title' => 'About ' . $site, 'nav' => 'about', 'canonical' => page_url('about'),
    'description' => excerpt(setting('about_text'), 200),
    'schema' => [['@context' => 'https://schema.org', '@type' => 'AboutPage', 'name' => 'About ' . $site, 'url' => page_url('about'), 'mainEntity' => org_schema()], breadcrumb_schema([['Home', url('')], ['About', null]])],
];
include __DIR__ . '/includes/header.php';
?>
<section class="page-section active" id="page-about">
    <?= breadcrumb_html([['Home', url('')], ['About', null]]) ?>
    <div class="panel">
        <div class="panel-header">ABOUT <?= e(strtoupper($site)) ?></div>
        <div class="panel-body prose">
            <p class="lead"><?= nl2br(e(setting('about_text'))) ?></p>

            <h2>What we do</h2>
            <p><?= e($site) ?> is a document library built for Kenya. Teachers, students, parents, job seekers, farmers, entrepreneurs, community groups and NGOs come here for the practical documents they need to get work done: schemes of work and lesson plans, revision notes and past papers, CV and cover-letter templates, business plans, constitutions, forms and guides.</p>
            <p>Every document has its own page where you can see what it contains <strong>before</strong> you download or pay: a protected preview of the first pages, the opening text, key points, the number of pages, the file format and size, and reviews from verified buyers.</p>
            <?php if ($cats) { echo '<p>Popular sections: '; $l = []; foreach ($cats as $c) { $l[] = '<a href="' . e(cat_url($c)) . '">' . e($c['name']) . '</a>'; } echo implode(' · ', $l) . '.</p>'; } ?>

            <h2>Where the documents come from</h2>
            <p>Documents are prepared or sourced by our team and by community contributors — teachers, professionals and organisations who share their own work. Every upload is checked by a person before it is published: we look at whether the file opens, matches its title and description, is useful, and does not infringe anyone’s rights. Documents that are outdated, wrong or reported by readers are corrected or removed.</p>
            <p>We respect copyright. If you own a document that appears here without your permission, see our <a href="<?= e(page_url('copyright')) ?>">Copyright &amp; takedown policy</a> — we act on valid requests quickly.</p>

            <h2>Our promise to buyers</h2>
            <ul>
                <li><strong>See before you pay.</strong> Previews and the opening text show you exactly what you get.</li>
                <li><strong>Pay simply.</strong> M-Pesa STK prompt or PayBill through a secure payment hub. No account, no card, nothing renews.</li>
                <li><strong>Yours to keep.</strong> A purchase is saved in <a href="<?= e(page_url('library')) ?>">My Library</a> on your device. Download it or read it online as often as you need.</li>
                <li><strong>Never pay twice.</strong> Changed phone or lost the link? <a href="<?= e(page_url('recover')) ?>">Recover your purchase</a> with the M-Pesa code from your SMS.</li>
                <li><strong>Real people help.</strong> If something goes wrong, <a href="<?= e(page_url('contact')) ?>">contact us</a> and a member of the team will sort it out.</li>
            </ul>

            <h2>Free and premium</h2>
            <p>Many documents are free to download. Others are premium: their authors and our team put significant work into them, and the small price keeps the library growing and maintained. <?= pass_plans() ? 'If you need many documents, a <a href="' . e(page_url('premium')) . '">subscription</a> unlocks all premium documents for a day, a week, a month or a term with one payment — never charged automatically.' : '' ?></p>

            <?php if ($st['docs'] ?? 0) { ?>
            <h2>In numbers</h2>
            <p><?= num($st['docs']) ?> published documents in <?= num($st['categories'] ?? 0) ?> categories<?= !empty($st['downloads']) ? ', downloaded ' . num($st['downloads']) . ' times' : '' ?>.</p>
            <?php } ?>

            <h2>Contact</h2>
            <p>Questions, suggestions or a document you need? <a href="<?= e(page_url('contact')) ?>">Send us a message</a><?= setting('site_email') ? ' or email <a href="mailto:' . e(setting('site_email')) . '">' . e(setting('site_email')) . '</a>' : '' ?><?= setting('site_phone') ? ', or call / WhatsApp ' . e(setting('site_phone')) : '' ?>. Can’t find something? <a href="<?= e(page_url('request-document')) ?>">Request a document</a> and we will try to source it for you.</p>
            <p class="muted">Powered by Editoria Cloud Systems · <a href="<?= e(page_url('help')) ?>">Help &amp; FAQ</a> · <a href="<?= e(page_url('privacy-policy')) ?>">Privacy</a> · <a href="<?= e(page_url('terms')) ?>">Terms</a></p>
            <div class="flex mt-4">
                <a class="btn-classic primary" href="<?= e(page_url('contribute')) ?>">🤝 CONTRIBUTE A RESOURCE</a>
                <a class="btn-classic" href="<?= e(page_url('contact')) ?>">✉ CONTACT US</a>
            </div>
        </div>
    </div>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
