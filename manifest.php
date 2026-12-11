<?php
/** PATADOCS — web app manifest (/manifest.webmanifest): lets phones "Add to Home screen" / install the site like an app. */
define('PD_NO_SESSION', true);
require __DIR__ . '/includes/init.php';
header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: public, max-age=86400');
$name = setting('site_name', 'PATADOCS');
echo json_encode([
    'name' => $name . ' — ' . setting('tagline', 'Find the Document You Need.'),
    'short_name' => mb_substr($name, 0, 12),
    'description' => setting('seo_default_description'),
    'start_url' => url('') . '?source=pwa',
    'scope' => url(''),
    'id' => url(''),
    'display' => 'standalone',
    'background_color' => '#c0c0c0',
    'theme_color' => '#000080',
    'lang' => 'en-KE',
    'icons' => [
        ['src' => asset('images/icon-192.png'), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any maskable'],
        ['src' => asset('images/icon-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any maskable'],
    ],
    'shortcuts' => [
        ['name' => 'My Library', 'url' => page_url('library'), 'icons' => [['src' => asset('images/icon-192.png'), 'sizes' => '192x192']]],
        ['name' => 'Search documents', 'url' => page_url('search'), 'icons' => [['src' => asset('images/icon-192.png'), 'sizes' => '192x192']]],
    ],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
