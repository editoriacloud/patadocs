<?php
/**
 * PATADOCS — content intelligence (no external AI service, no API key): turns a document's extracted text into
 * readable, indexable page content, the way document sites that rank well do it.
 *   • doc_text_html()     → the opening pages as real HTML (paragraphs + headings) — text Google and readers can use
 *   • doc_outline()       → "What's inside": headings / sections detected in the text
 *   • doc_key_points()    → extractive summary: the most informative sentences, in document order
 *   • doc_auto_description(), doc_auto_tags() → used by Automation to fill EMPTY fields (never overwrites an admin's text)
 *   • doc_faq()           → practical questions about this specific file (pages, format, editing, payment, access)
 *   • doc_word_count() / doc_is_thin() → pages with almost no text get noindex + no ads (AdSense "low value content")
 */

function content_stopwords(): array
{
    static $s = null;
    if ($s === null) {
        $s = array_flip(explode(' ', 'a an the and or but if of to in on at by for with from as is are was were be been being this that these those it its into than then there their they them he she his her we our you your i me my not no yes do does did done have has had having will would shall should can could may might must also such which who whom whose what when where why how all any each every both few more most other some own same so too very just only over under again further once here out up down off above below between through during before after about against per via etc page pages section use used using one two three new'));
    }
    return $s;
}

/** Splits extracted text into pages (form feeds kept by the extractor), each a list of cleaned lines. */
function doc_text_pages(string $text): array
{
    $out = [];
    foreach (preg_split('/\f/u', $text) as $page) {
        $lines = [];
        foreach (preg_split('/\R/u', $page) as $l) { $l = trim(preg_replace('/\s+/u', ' ', $l)); if ($l !== '') { $lines[] = $l; } }
        if ($lines) { $out[] = $lines; }
    }
    return $out;
}

/** Is this line a heading? (short, no closing punctuation, capitalised / numbered / a known section word) */
function content_is_heading(string $line, string $next = ''): bool
{
    $len = mb_strlen($line);
    if ($len < 3 || $len > 80 || !preg_match('/\p{L}{2}/u', $line)) { return false; }
    if (preg_match('/[.,;:!?]$/u', $line) && !preg_match('/^\d+(\.\d+)*\s/u', $line)) { return false; }
    if (preg_match('/^(chapter|section|unit|topic|week|term|part|lesson|module|strand|sub-strand|question|paper|appendix)\b/iu', $line)) { return true; }
    if (preg_match('/^(\d+(\.\d+)*|[IVX]+\.|[A-Z]\.)\s+\p{Lu}/u', $line)) { return true; }
    $letters = preg_replace('/[^\p{L}]/u', '', $line);
    if ($letters !== '' && mb_strtoupper($letters) === $letters && mb_strlen($letters) >= 4) { return true; }       // ALL CAPS
    $words = preg_split('/\s+/u', $line);
    if (count($words) <= 8 && $next !== '' && preg_match('/^\p{Lu}/u', $next)) {
        $caps = 0; foreach ($words as $w) { if (preg_match('/^\p{Lu}/u', $w)) { $caps++; } }
        return $caps >= max(1, (int)ceil(count($words) * 0.6));                                                         // Title Case line
    }
    return false;
}

/**
 * The document's opening text as HTML: headings + paragraphs (wrapped PDF lines are joined back into paragraphs).
 * Stops after $maxWords words. Returns ['html', 'words', 'truncated', 'pages_used'].
 */
function doc_text_html(string $text, int $maxWords, int $maxPages = 0): array
{
    $pages = doc_text_pages($text);
    $html = ''; $words = 0; $truncated = false; $used = 0; $para = '';
    $flush = function () use (&$para, &$html) { if ($para !== '') { $html .= '<p>' . e($para) . "</p>\n"; $para = ''; } };
    foreach ($pages as $pi => $lines) {
        if ($maxPages > 0 && $pi >= $maxPages) { $truncated = true; break; }
        $used++;
        foreach ($lines as $i => $line) {
            $n = count(preg_split('/\s+/u', $line));
            if ($words + $n > $maxWords) { $truncated = true; break 2; }
            $words += $n;
            if (content_is_heading($line, $lines[$i + 1] ?? '')) { $flush(); $html .= '<h3>' . e(mb_convert_case(mb_strtolower($line), MB_CASE_TITLE) === $line ? $line : (mb_strtoupper($line) === $line ? mb_convert_case(mb_strtolower($line), MB_CASE_TITLE) : $line)) . "</h3>\n"; continue; }
            if (preg_match('/^([•\-\*▪●○◦]|\d+[.)]|[a-z][.)])\s+/u', $line)) { $flush(); $html .= '<p class="li">' . e($line) . "</p>\n"; continue; }
            $para .= ($para === '' ? '' : (preg_match('/-$/u', $para) ? '' : ' ')) . $line;
            if (preg_match('/[.!?:]["”’)]?$/u', $line) && mb_strlen($line) < 60) { $flush(); }   // a short line that ends a sentence ends the paragraph
        }
        $flush();
    }
    $flush();
    if ($maxPages > 0 && count($pages) > $maxPages) { $truncated = true; }
    return ['html' => $html, 'words' => $words, 'truncated' => $truncated, 'pages_used' => $used];
}

/** "What's inside": up to $max distinct headings found in the text. */
function doc_outline(string $text, int $max = 12): array
{
    $out = []; $seen = [];
    foreach (doc_text_pages($text) as $lines) {
        foreach ($lines as $i => $l) {
            if (!content_is_heading($l, $lines[$i + 1] ?? '')) { continue; }
            if (preg_match('/^\p{L}+\s*\d+$/u', $l)) { continue; }                     // "Section 1", "Page 3": not informative
            $k = mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', $l));
            if ($k === '' || isset($seen[$k])) { continue; }
            $seen[$k] = 1;
            $out[] = mb_strtoupper($l) === $l ? mb_convert_case(mb_strtolower($l), MB_CASE_TITLE) : $l;
            if (count($out) >= $max) { return $out; }
        }
    }
    return $out;
}

/** Sentences of the text (wrapped lines joined), each 6–45 words. */
function content_sentences(string $text): array
{
    $flat = '';
    foreach (doc_text_pages($text) as $lines) {
        foreach ($lines as $i => $l) { $flat .= content_is_heading($l, $lines[$i + 1] ?? '') ? "\n" : $l . (preg_match('/[.!?:]$/u', $l) ? "\n" : ' '); }
        $flat .= "\n";
    }
    $out = [];
    foreach (preg_split('/(?<=[.!?])\s+(?=\p{Lu})|\n+/u', $flat) as $s) {
        $s = trim(preg_replace('/\s+/u', ' ', $s));
        $n = count(preg_split('/\s+/u', $s));
        if ($n >= 6 && $n <= 45 && preg_match('/\p{Ll}{3}/u', $s)) { $out[] = $s; }      // needs lower-case words: skips ALL-CAPS titles
    }
    return $out;
}

/** Content words of a text with their frequency. */
function content_terms(string $text): array
{
    $stop = content_stopwords(); $freq = [];
    preg_match_all('/\p{L}[\p{L}\'-]{2,}/u', mb_strtolower($text), $m);
    foreach ($m[0] as $w) { if (!isset($stop[$w]) && mb_strlen($w) >= 3) { $freq[$w] = ($freq[$w] ?? 0) + 1; } }
    arsort($freq);
    return $freq;
}

/** Extractive summary: the $n most informative distinct sentences, in document order. */
function doc_key_points(string $text, int $n = 5): array
{
    $sents = content_sentences(mb_substr($text, 0, 60000));
    if (count($sents) < 3) { return []; }
    $freq = content_terms(implode(' ', $sents));
    $top = array_slice($freq, 0, 40, true);
    $scores = [];
    foreach ($sents as $i => $s) {
        $terms = content_terms($s); $sc = 0;
        foreach ($terms as $w => $c) { $sc += $top[$w] ?? 0; }
        $len = count(preg_split('/\s+/u', $s));
        $scores[$i] = $sc / pow(max(8, $len), 0.6) * (1 + 0.3 / (1 + $i / 10));   // informative, not too long, slight preference for early sentences
    }
    arsort($scores);
    $picked = []; $keys = [];
    foreach (array_keys($scores) as $i) {
        $k = implode(' ', array_slice(array_keys(content_terms($sents[$i])), 0, 4));
        if (isset($keys[$k])) { continue; }                                   // skip near-duplicates (repeated templates)
        $keys[$k] = 1; $picked[] = $i;
        if (count($picked) >= $n) { break; }
    }
    sort($picked);
    return array_map(function ($i) use ($sents) { return $sents[$i]; }, $picked);
}

/** Up to $n tag suggestions: frequent content words of the document that are not already in its title/category. */
function doc_auto_tags(array $d, int $n = 6): array
{
    $text = (string)$d['content_text'];
    if ($text === '') { return []; }
    $exclude = content_terms((string)$d['title'] . ' ' . (string)($d['category_name'] ?? ''));
    $freq = content_terms(mb_substr($text, 0, 40000));
    $out = [];
    foreach ($freq as $w => $c) {
        if ($c < 3 || isset($exclude[$w]) || preg_match('/\d/u', $w) || mb_strlen($w) < 4) { continue; }
        $out[] = $w;
        if (count($out) >= $n) { break; }
    }
    return $out;
}

/** A factual description for a document whose description is empty (Automation; the admin can edit it). */
function doc_auto_description(array $d): string
{
    $fmt = doc_ext_label((string)$d['file_ext']);
    $type = trim((string)$d['doc_type']) !== '' ? mb_strtolower((string)$d['doc_type']) : 'document';
    $crumbs = array_map(function ($c) { return $c['name']; }, cat_breadcrumb($d['category_id'] ? (int)$d['category_id'] : null));
    $s = $d['title'] . ' is a ' . ($d['pages'] ? (int)$d['pages'] . '-page ' : '') . $fmt . ' ' . $type . ($crumbs ? ' for ' . implode(' › ', $crumbs) : '') . '.';
    $text = (string)$d['content_text'];
    $outline = $text !== '' ? doc_outline($text, 6) : [];
    if (count($outline) >= 2) { $s .= ' It covers: ' . implode('; ', array_slice($outline, 0, 6)) . '.'; }
    $kp = $text !== '' ? doc_key_points($text, 2) : [];
    if ($kp) { $s .= ' ' . implode(' ', $kp); }
    $s .= in_array(strtolower((string)$d['file_ext']), ['doc', 'docx'], true) ? ' The Word file is fully editable.' : '';
    return mb_substr($s, 0, 1500);
}

/** Words of real content a visitor (and Google) gets on the page: description + the text shown. */
function doc_word_count(array $d, int $shownTextWords): int
{
    return count(preg_split('/\s+/u', trim(strip_tags((string)$d['description'])), -1, PREG_SPLIT_NO_EMPTY)) + $shownTextWords;
}

/** Too little to be a useful page on its own (no ads; optionally noindex). Settings → Sales & access → "Thin page". */
function doc_is_thin(array $d, int $shownTextWords): bool
{
    $min = (int)setting('thin_page_words', 60);
    return $min > 0 && doc_word_count($d, $shownTextWords) < $min && !doc_preview_urls($d);
}

/** Practical questions and answers about this file — shown on the page. */
function doc_faq(array $d, bool $isFree): array
{
    $fmt = doc_ext_label((string)$d['file_ext']); $ext = strtolower((string)$d['file_ext']);
    $q = [];
    $q[] = ['What format is “' . $d['title'] . '”?', 'It is a ' . $fmt . ' file (.' . $ext . ')' . ($d['pages'] ? ' with ' . pages_label($d['pages']) : '') . ', ' . fmt_size($d['file_size']) . '. '
        . (in_array($ext, ['doc', 'docx'], true) ? 'You can open and edit it in Microsoft Word, WPS Office or Google Docs, and print it.' : ($ext === 'pdf' ? 'It opens on any phone or computer with a PDF reader, and prints cleanly.' : 'It opens on any phone or computer.'))];
    if ($isFree) {
        $q[] = ['Is it really free?', 'Yes. Press “Download free” — no account or payment needed.'];
    } else {
        $q[] = ['How do I pay and download it?', 'Press “Buy & download”, pay ' . money($d['price']) . ' with M-Pesa (STK prompt or PayBill), and the document opens immediately — download it or read it online. No account needed.'];
        $q[] = ['What if the download fails or I change phones?', 'Your purchase is saved in My Library on your device, and the download button keeps working. On another phone, use “Recover purchase” with the M-Pesa code from your SMS. You never pay twice.'];
    }
    $q[] = ['Can I see it before I ' . ($isFree ? 'download' : 'buy') . '?', 'Yes — the preview and the text on this page show the opening pages exactly as they appear in the file.'];
    return $q;
}
