<?php
/** AJAX: Buy button — creates the order + its Hub invoice and returns the payment intent id for EditoriaPay.open({ token }). */
define('PD_AJAX', true);
require __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/payment_hub.php';

if (!is_post()) { json_out(['ok' => false, 'message' => 'Invalid request.'], 405); }
csrf_check(true);
$t = post_str('type', 12); $type = in_array($t, ['collection', 'pass'], true) ? $t : 'doc';
$r = checkout_start($type, post_int('id'));
if ($r['ok']) {
    // token = payment intent id for EditoriaPay.open(); status_url = our page that follows the Hub status
    json_out($r + ['status_url' => url('payment.php?ref=' . rawurlencode($r['ref']) . '&k=' . rawurlencode($r['key']))]);
}
json_out(['ok' => false, 'message' => $r['message'], 'owned' => !empty($r['owned']), 'library_url' => $r['library_url'] ?? ''], !empty($r['owned']) ? 200 : 400);
