<?php
// Web app manifest generated per install so icons and start page work in a subfolder (XAMPP) or at a site root.
require_once __DIR__ . '/../lib/app.php';
header('Content-Type: application/manifest+json');
echo json_encode([
    'name' => 'GhanaFinePay',
    'short_name' => 'GhanaFinePay',
    'description' => 'Academic pilot of a traffic fine system. Test data only.',
    'start_url' => u('/index.php'),
    'scope' => u('/'),
    'display' => 'standalone',
    'orientation' => 'portrait',
    'background_color' => '#060a09',
    'theme_color' => '#060a09',
    'icons' => [
        ['src' => u('/assets/icons/icon-192.png'), 'sizes' => '192x192', 'type' => 'image/png'],
        ['src' => u('/assets/icons/icon-512.png'), 'sizes' => '512x512', 'type' => 'image/png'],
        ['src' => u('/assets/icons/maskable-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
    ],
], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
