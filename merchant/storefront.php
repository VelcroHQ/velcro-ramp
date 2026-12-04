<?php

declare(strict_types=1);

/**
 * Store subdomains (e.g. megamind.usevelcro.com) use this folder (merchant/) as their document root,
 * but the store itself lives once, in ../store: the same files ramp.usevelcro.com/m/{slug} serves.
 * .htaccess sends every non-API request on a store subdomain here, and this serves the file from
 * there, so one push updates every store. Don't copy the store into this folder again; that copy
 * went stale for weeks.
 *
 * Also served: the coin and bank logos in ../logos, a few site-wide images, and the logos merchants
 * upload (kept in ./logos, linked as /merchant/logos/{file}). Anything else gets the store page.
 */

$root = dirname(__DIR__);
$storeDir = $root . '/store';

$types = [
    'html' => 'text/html; charset=UTF-8',
    'css' => 'text/css; charset=UTF-8',
    'js' => 'application/javascript; charset=UTF-8',
    'png' => 'image/png',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'webp' => 'image/webp',
    'gif' => 'image/gif',
    'svg' => 'image/svg+xml',
    'ico' => 'image/x-icon',
];
$uploadTypes = ['png', 'jpg', 'jpeg', 'webp'];
$siteFiles = ['velcro_favicon.png', 'velcro_logo.png', 'apple-touch-icon.png', 'og-image.png', 'favicon.ico'];

$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
$path = '/' . ltrim($path, '/');

/** The real path of $file if it sits inside $dir and is a file we serve, else null. */
function storefrontFile(string $dir, string $file, array $allowed): ?string
{
    $base = realpath($dir);
    $real = realpath($dir . '/' . $file);
    if ($base === false || $real === false || !is_file($real)) {
        return null;
    }
    if (strncmp($real, $base . DIRECTORY_SEPARATOR, strlen($base) + 1) !== 0) {
        return null; // outside the folder (../ or a link)
    }
    if (preg_match('#(^|[\\\\/])\.#', substr($real, strlen($base)))) {
        return null; // dotfiles such as .htaccess
    }
    $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
    return in_array($ext, $allowed, true) ? $real : null;
}

$all = array_keys($types);
$file = null;
if (preg_match('#^/merchant/logos/([^/]+)$#', $path, $m)) {
    $file = storefrontFile(__DIR__ . '/logos', $m[1], $uploadTypes);
}
if ($file === null && preg_match('#^/logos/(.+)$#', $path, $m)) {
    $file = storefrontFile($root . '/logos', $m[1], $all)
        ?? storefrontFile(__DIR__ . '/logos', $m[1], $uploadTypes);
}
if ($file === null && preg_match('#^/store/(.+)$#', $path, $m)) {
    $file = storefrontFile($storeDir, $m[1], $all);
}
if ($file === null && preg_match('#^/(terms|privacy)/?$#', $path, $m)) {
    $file = storefrontFile($storeDir, $m[1] . '.html', ['html']);
}
if ($file === null && preg_match('#^/([^/]+)$#', $path, $m)) {
    $file = in_array($m[1], $siteFiles, true)
        ? storefrontFile($root, $m[1], $all)
        : storefrontFile($storeDir, $m[1], $all);
}

$isPage = false;
if ($file === null) {
    // Asking for a missing image or script gets a 404, not the store page dressed up as one.
    if (preg_match('#\.(png|jpe?g|webp|gif|svg|ico|css|js|map|txt|xml|json)$#i', $path)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: no-cache');
        echo "Not found\n";
        exit;
    }
    $file = $storeDir . '/index.html';
    $isPage = true;
}

$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
$mtime = (int) filemtime($file);
$size = (int) filesize($file);
$etag = '"' . dechex($mtime) . '-' . dechex($size) . '"';

header('Content-Type: ' . $types[$ext]);
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
header('ETag: ' . $etag);
// Pages, styles and scripts are checked every time (a quick 304 when unchanged), so a push shows
// at once. Images change rarely.
header(in_array($ext, ['html', 'css', 'js'], true) ? 'Cache-Control: no-cache' : 'Cache-Control: public, max-age=604800');
if ($isPage) {
    header('X-Robots-Tag: noindex');
}

$inm = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
if ($inm !== '' && in_array($etag, array_map('trim', explode(',', $inm)), true)) {
    http_response_code(304);
    exit;
}

header('Content-Length: ' . $size);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
    exit;
}
readfile($file);
