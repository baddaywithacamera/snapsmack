<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/core/trusted-html.php';
require_once dirname(__DIR__) . '/core/skin-view-contract.php';

$response = [
    'status' => 200, 'kind' => 'post', 'item' => ['id' => 7, 'title' => 'Public'],
    'pdo' => 'secret', 'settings' => ['secret' => 'no'], 'request' => ['token' => 'no'],
];
$presentation = ['site_name' => 'Example', 'base_url' => '/', 'favicon_url' => '/adorable.ico', 'skin_custom_style' => snapsmack_trusted_html('<p>style-token</p>'), 'database_password' => 'no'];
$view = snapsmack_build_skin_view($response, $presentation);
if (isset($view['response']['pdo'], $view['response']['settings'], $view['response']['request'])
    || isset($view['site']['database_password'])) {
    throw new RuntimeException('Broad authority leaked into the view model.');
}
$reason = null;
if (!snapsmack_validate_skin_view($view, $reason)) throw new RuntimeException('Valid view model was rejected.');
if (!isset($view['site']['skin_custom_style'])) throw new RuntimeException('CMS skin-style token was stripped from the bounded presentation model.');
if (($view['site']['favicon_url'] ?? '') !== '/adorable.ico') throw new RuntimeException('CMS favicon selection was stripped from the bounded presentation model.');
$bad = $view; $bad['version'] = 999;
if (snapsmack_validate_skin_view($bad, $reason)) throw new RuntimeException('Unknown view-model version was accepted.');
$bad = $view; $bad['response']['object'] = new stdClass();
if (snapsmack_validate_skin_view($bad, $reason)) throw new RuntimeException('Object authority entered the view model.');
$fallback = snapsmack_safe_fallback_view();
if (($fallback['response']['kind'] ?? '') !== 'safe_fallback') throw new RuntimeException('Safe fallback model is absent.');

$source = (string)file_get_contents(dirname(__DIR__) . '/core/skin-view-contract.php');
foreach (['$pdo', '$_GET', '$_POST', '$_REQUEST', '$_SERVER', '$settings'] as $forbidden) {
    if (str_contains($source, $forbidden)) throw new RuntimeException("View contract owns forbidden ambient authority: {$forbidden}");
}
echo "Bounded skin view-model contract regression passed.\n";

// ===== SNAPSMACK EOF =====
