<?php
/** PATADOCS — Help & FAQ: buying, downloading on phones, recovering purchases, passes, contributing, policies. */
require __DIR__ . '/includes/init.php';
$site = setting('site_name', 'PATADOCS');
$passes = pass_plans();
$days = (int)setting('purchase_access_days', 0);
$sections = [
    'Buying a document' => [
        ['How do I buy a document?', 'Open the document, press <strong>Buy &amp; download</strong> and pay with M-Pesa — either approve the STK prompt that appears on your phone, or pay by PayBill with the details shown. As soon as M-Pesa confirms, your document opens: you can download it and read it online. You do not need an account.'],
        ['Is paying safe?', 'Payments are processed by a secure payment hub that talks to M-Pesa. ' . e($site) . ' never sees your M-Pesa PIN. You only pay the price shown, once — nothing is charged again automatically.'],
        ['Can I see a document before paying?', 'Yes. Every document page shows a protected preview of the first pages, the opening text, key points, the number of pages, the file format and size, and reviews from people who bought it.'],
        ['I was charged but the page kept waiting.', 'Your money is safe. M-Pesa confirmations normally arrive within a minute, sometimes a few minutes. Stay on the page, or open <a href="' . e(page_url('library')) . '">My Library</a> later — the purchase appears as soon as it is confirmed. You can also enter the M-Pesa code from your SMS on <a href="' . e(page_url('recover')) . '">Recover purchase</a> to open it immediately.'],
        ['What if a document is not what I expected?', 'If a document is not what its page described, or a file does not open, <a href="' . e(page_url('contact')) . '">contact us</a> with your M-Pesa code and we will make it right. See our <a href="' . e(page_url('terms')) . '">Terms of Use</a> for refunds.'],
    ],
    'Downloading and opening files' => [
        ['How many times can I download a document I bought?', 'As many times as you need' . ($days > 0 ? ' for ' . $days . ' days after buying' : '') . '. Your purchase is saved in <a href="' . e(page_url('library')) . '">My Library</a> on the device you used. A fair-use limit per day only stops links from being shared publicly.'],
        ['The download does not start on my phone.', 'If you opened the link from Facebook, WhatsApp, TikTok or Instagram, you are inside that app’s browser, which often blocks downloads. Tap the <strong>⋮</strong> or share menu and choose <strong>Open in Chrome</strong> (iPhone: <strong>Open in Safari</strong>). Or press <strong>📖 Read online</strong> — it works inside any browser.'],
        ['The file downloaded but will not open.', 'PDF files need a PDF reader (most phones have one; otherwise install a free one like Google PDF Viewer or Adobe Acrobat). Word files (.docx) open in Microsoft Word, WPS Office or Google Docs. You can always read your document with <strong>📖 Read online</strong>.'],
        ['Where is my downloaded file?', 'On Android: open the <strong>Files</strong> or <strong>Downloads</strong> app. On iPhone: the <strong>Files</strong> app → Downloads. On a computer: your Downloads folder.'],
        ['Can I edit or print the documents?', 'Word documents are fully editable. PDFs print cleanly; to edit a PDF you need a PDF editor. Templates are made to be filled in with your own details.'],
    ],
    'Lost purchases and new phones' => [
        ['I changed my phone / cleared my browser. How do I get my document back?', 'Open <a href="' . e(page_url('recover')) . '">Recover purchase</a> and enter the M-Pesa code from your payment SMS (for example SGH7X1YZ2A). You can even paste the whole SMS. Your purchase opens and is added to My Library on the new device.'],
        ['I deleted the M-Pesa SMS.', 'Use your invoice reference and the phone number you paid with on the Recover page, or find the code in your M-Pesa statement (M-Pesa app or *234#). Still stuck? <a href="' . e(page_url('contact')) . '">Contact us</a> with the phone number, amount and date — we will find it.'],
        ['Do I need an account?', 'No. Your device remembers your purchases, and your M-Pesa code is your proof of purchase on any other device. An <a href="' . e(page_url('account')) . '">account</a> is optional: sign in and every purchase and subscription is on every device.'],
        ['I lost my purchase — what is the fastest way back?', 'Open <a href="' . e(page_url('recover')) . '">Recover purchase</a> and paste your M-Pesa SMS. You can also type the phone number that paid (we then ask the amount), or your e-mail. Still stuck? Send the help request there: we keep searching automatically and e-mail you when it is found.'],
    ],
];
if ($passes) {
    $sections['Subscriptions'] = [
        ['What is a subscription?', 'One M-Pesa payment unlocks every premium document for a period — a day, a week, a month or a term (each plan has a fair-use number of documents a day). See the <a href="' . e(page_url('premium')) . '">plans</a>.'],
        ['Will I be charged automatically?', 'No. Nothing is ever charged automatically. We remind you by e-mail before it ends, and you renew in one tap from <a href="' . e(page_url('account')) . '">My Account</a>.'],
        ['I renewed before my plan ended — do I lose days?', 'No. The new period starts when the current one ends.'],
        ['How do I use my subscription on another phone?', 'Sign in to your account on the new phone — or recover it there with the M-Pesa code you paid with.'],
    ];
}
$sections['Sharing and requesting documents'] = [
    ['Can I share my own documents?', 'Yes — <a href="' . e(page_url('contribute')) . '">contribute a resource</a>. Our team reviews it, and with your permission we credit you on the document page.'],
    ['I can’t find the document I need.', '<a href="' . e(page_url('request-document')) . '">Request it</a>. Tell us exactly what you need; we try to source requested documents quickly and the most requested ones first.'],
    ['A document is wrong, outdated or copied.', 'Press <strong>Report document</strong> on its page. Copyright owners can also use our <a href="' . e(page_url('copyright')) . '">takedown process</a>.'],
];
$meta = ['title' => 'Help & FAQ', 'nav' => 'help', 'canonical' => page_url('help'),
    'description' => 'How to buy, download, read and recover documents on ' . $site . ' with M-Pesa — answers for phones, lost purchases and more.',
    'schema' => [breadcrumb_schema([['Home', url('')], ['Help & FAQ', null]])]];
include __DIR__ . '/includes/header.php';
?>
<section class="page-section active" id="page-help">
    <?= breadcrumb_html([['Home', url('')], ['Help & FAQ', null]]) ?>
    <div class="panel"><div class="panel-header">❓ HELP &amp; FAQ</div>
    <div class="panel-body">
        <div class="help-quick">
            <a class="feature-card" href="<?= e(page_url('library')) ?>"><span class="feature-icon">📚</span><div class="feature-title">My Library</div><div class="feature-desc">Your purchases on this device</div></a>
            <a class="feature-card" href="<?= e(page_url('recover')) ?>"><span class="feature-icon">🧾</span><div class="feature-title">Recover a purchase</div><div class="feature-desc">With your M-Pesa code</div></a>
            <a class="feature-card" href="<?= e(page_url('request-document')) ?>"><span class="feature-icon">📝</span><div class="feature-title">Request a document</div><div class="feature-desc">We will try to find it</div></a>
            <a class="feature-card" href="<?= e(page_url('contact')) ?>"><span class="feature-icon">✉</span><div class="feature-title">Contact us</div><div class="feature-desc">A real person replies</div></a>
        </div>
        <?php foreach ($sections as $title => $qs) { ?>
            <h2 class="section-title"><?= e($title) ?></h2>
            <div class="faq"><?php foreach ($qs as $q) { echo '<details><summary>' . e($q[0]) . '</summary><p>' . $q[1] . '</p></details>'; } ?></div>
        <?php } ?>
    </div></div>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
