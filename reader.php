<?php
/**
 * PATADOCS — built-in reader for purchased documents (and documents unlocked with a pass).
 * Renders the file in the page with PDF.js (bundled locally under assets/js/vendor/pdfjs, Apache-2.0), so it works where
 * downloads don't: Facebook / WhatsApp / TikTok in-app browsers, Android phones that can't open PDFs, low storage.
 * Word files are converted to PDF once (LibreOffice) and cached; images are shown as they are.
 */
require __DIR__ . '/includes/init.php';

$back = [['📚 MY LIBRARY', page_url('library')], ['🧾 RECOVER PURCHASE', page_url('recover')]];
$chk = access_check(get_str('o', 20), get_str('k', 40), get_int('d'));
if (!$chk['ok']) {
    $why = ['unpaid' => 'This payment has not been confirmed yet.', 'ended' => 'The access period for this purchase has ended.', 'unavailable' => 'This file is temporarily unavailable — your purchase is safe. Please try again later or contact us.',
        'refunded' => 'This order was refunded.', 'not_covered' => 'This document is not part of this purchase.'];
    abort_page(404, 'Cannot open this document', $why[$chk['reason']] ?? 'This link is not valid. Open the document from My Library, or recover your purchase with your M-Pesa code.', $back);
}
$o = $chk['order']; $doc = $chk['doc'];
library_add($o);
$ext = strtolower((string)$doc['file_ext']);
$isImage = in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true);
$fileUrl = access_url($o, (int)$doc['id'], 'file');
$dlUrl = access_url($o, (int)$doc['id']);
$canRead = reader_supports($doc);
$meta = ['title' => 'Reading: ' . $doc['title'], 'robots' => 'noindex,nofollow', 'nav' => ''];
include __DIR__ . '/includes/header.php';
?>
<section class="page-section active" id="page-reader">
    <div class="reader-bar">
        <a class="btn-classic btn-sm" href="<?= e(page_url('library')) ?>">↩ LIBRARY</a>
        <strong class="reader-title"><?= e($doc['title']) ?></strong>
        <?php if (!$isImage) { ?>
            <span class="reader-pages"><button type="button" class="btn-classic btn-sm" id="rdPrev" aria-label="Previous page">◀</button>
            <span id="rdCount">…</span>
            <button type="button" class="btn-classic btn-sm" id="rdNext" aria-label="Next page">▶</button></span>
            <span class="reader-zoom"><button type="button" class="btn-classic btn-sm" id="rdOut" aria-label="Zoom out">−</button><span id="rdZoom">Fit</span><button type="button" class="btn-classic btn-sm" id="rdIn" aria-label="Zoom in">+</button></span>
        <?php } ?>
        <a class="btn-classic success btn-sm" href="<?= e($dlUrl) ?>">⬇ DOWNLOAD</a>
    </div>
    <?= in_app_notice_html(url('reader.php?' . http_build_query(['o' => $o['order_code'], 'k' => $o['access_key'], 'd' => $doc['id']]))) ?>
    <?php if (!$canRead) { ?>
        <div class="alert alert-info">This file type cannot be shown in the reader on this server. Please use <strong>Download</strong> — it works as many times as you need.</div>
    <?php } elseif ($isImage) { ?>
        <div class="reader-doc"><img src="<?= e($fileUrl) ?>" alt="<?= e($doc['title']) ?>" style="max-width:100%;"></div>
    <?php } else { ?>
        <div class="reader-doc" id="readerDoc" data-src="<?= e($fileUrl) ?>" data-worker="<?= e(asset('js/vendor/pdfjs/pdf.worker.min.js')) ?>">
            <div class="reader-loading" id="rdLoading"><span class="spinner"></span> Opening your document… <?= $ext !== 'pdf' ? '(Word files take a few seconds the first time)' : '' ?></div>
        </div>
    <?php } ?>
</section>
<?php if ($canRead && !$isImage) { $meta['foot_extra'] = '<script src="' . e(asset('js/vendor/pdfjs/pdf.min.js')) . '"></script><script src="' . e(asset('js/reader.js')) . '"></script>'; } ?>
<?php include __DIR__ . '/includes/footer.php'; ?>
