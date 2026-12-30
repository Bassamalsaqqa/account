// Apply only to existing content-hashed assets served from disposable Vite output.
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (is_string($path) && preg_match('~^/build/assets/[a-zA-Z0-9._-]+-[a-zA-Z0-9_-]{8,}\\.(css|js|woff2)$~D', $path, $match)) {
    $source = dirname(__DIR__, 3).'/public'.$path;
    if (is_file($source) && !is_link($source)) {
        $types = ['css' => 'text/css', 'js' => 'application/javascript', 'woff2' => 'font/woff2'];
        header('Content-Type: '.$types[$match[1]]);
        header('Cache-Control: public, max-age=31536000, immutable');
        if ($match[1] !== 'woff2' && str_contains($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '', 'gzip')) {
            $cached = $source.'.gz';
            if (!is_file($cached) || is_link($cached)) {http_response_code(500);return;}
            $source = $cached;
            header('Content-Encoding: gzip');
            header('Vary: Accept-Encoding');
        }
        header('Content-Length: '.filesize($source));
        readfile($source);
        return;
    }
}

// Compress only the synthetic invoice HTML and the framework script on this loopback runner.
if (in_array($path, ['/invoices/create', '/livewire/livewire.min.js'], true)
    || (is_string($path) && str_ends_with($path,'/livewire.min.js'))) {
    ob_start('ob_gzhandler');
}
