<?php

/**
 * Only used by `php artisan serve`. PHP's own server sends the built files uncompressed and lets nobody keep them,
 * so a phone downloads the whole site again on every page. Everything else works as in Laravel's own server.php.
 */
$publicPath = getcwd();
$uri = urldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '');

if (preg_match('#^/build/assets/[\w. -]+\.(js|css|woff2|png|webp|jpe?g|svg)$#', $uri, $match) && is_file($publicPath.$uri)) {
    $types = ['js' => 'text/javascript', 'css' => 'text/css', 'woff2' => 'font/woff2', 'png' => 'image/png', 'webp' => 'image/webp', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'svg' => 'image/svg+xml'];
    $content = file_get_contents($publicPath.$uri);
    header('Content-Type: '.$types[$match[1]]);
    header('Cache-Control: public, max-age=31536000, immutable'); // a changed file gets another name
    if (in_array($match[1], ['js', 'css', 'svg'], true)) {
        header('Vary: Accept-Encoding');
        if (function_exists('gzencode') && str_contains($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '', 'gzip')) {
            $content = gzencode($content, 6);
            header('Content-Encoding: gzip');
        }
    }
    header('Content-Length: '.strlen($content));
    if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
        echo $content;
    }

    return true;
}

return require __DIR__.'/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php';
