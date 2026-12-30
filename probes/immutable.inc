// Apply only to existing content-hashed assets served from disposable Vite output.
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (is_string($path) && preg_match('~^/build/assets/[a-zA-Z0-9._-]+-[a-zA-Z0-9_-]{8,}\\.(css|js|woff2)$~D', $path, $match)) {
    $source = dirname(__DIR__, 3).'/public'.$path;
    if (is_file($source) && !is_link($source)) {
        $types = ['css' => 'text/css', 'js' => 'application/javascript', 'woff2' => 'font/woff2'];
        header('Content-Type: '.$types[$match[1]]);
        header('Cache-Control: public, max-age=31536000, immutable');
        header('Content-Length: '.filesize($source));
        readfile($source);
        return;
    }
}
