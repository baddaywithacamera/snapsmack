<?php
// Serves the STANLEY geometry fixtures as a small site and adds the real
// crossover + consent engines (the fixtures are rendered without scripts).
$geo  = getenv('GEO_DIR');
$repo = getenv('REPO_DIR');
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (preg_match('#^/assets/(js|css)/([a-z0-9-]+\.(js|css))$#', $path, $m)) {
    header('Content-Type: ' . ($m[3] === 'js' ? 'application/javascript' : 'text/css'));
    readfile($repo . '/assets/' . $m[1] . '/' . $m[2]);
    return true;
}
if ($path === '/skins/stanley/other-side.css') { header('Content-Type: text/css'); readfile($repo . '/skins/stanley/other-side.css'); return true; }
if (preg_match('#^/photo-[0-9]+x[0-9]+\.svg$#', $path)) { header('Content-Type: image/jpeg'); readfile($repo . '/projects/snapsmack-ca/img/pointnshoot-canon-thumb.jpg'); return true; }
if ($path === '/crossover.php') { header('Content-Type: application/json'); echo '{}'; return true; }
$map = ['/' => 'feed', '/archive' => 'archive', '/landing' => 'landing', '/post' => 'single'];
$kind = $map[$path] ?? 'page';
$html = file_get_contents($geo . '/stanley--' . $kind . '.html');
$inject = '<link rel="stylesheet" href="/skins/stanley/other-side.css">'
        . '<link rel="stylesheet" href="/assets/css/ss-engine-crossover.css">'
        . '<script src="/assets/js/ss-engine-consent.js"></script>'
        . '<script src="/assets/js/ss-engine-crossover.js"></script>';
echo str_replace('</body>', $inject . '</body>', $html);
return true;
