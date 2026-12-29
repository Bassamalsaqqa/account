<?php

declare(strict_types=1);

// Run only at build/deployment time. This script does not bootstrap Laravel or use a DB.
require dirname(__DIR__).'/vendor/autoload.php';

use App\Support\ReleaseIdentity;
use Symfony\Component\Process\Process;

/** Bind every Vite file to its relative path. A matching manifest alone cannot detect a stale or corrupt chunk. */
function releaseAssetDigest(string $directory): string
{
    $manifest = $directory.'/manifest.json';
    if (is_link($directory) || ! is_file($manifest) || is_link($manifest)) {
        throw new RuntimeException('A regular build directory and manifest are required.');
    }
    $entries = json_decode((string) file_get_contents($manifest), true, 32, JSON_THROW_ON_ERROR);
    if (! is_array($entries) || ! $entries) {
        throw new RuntimeException('Missing Vite entries.');
    }
    $expected = ['manifest.json' => true];
    $inputs = ['resources/js/app.js', 'resources/css/app.css', 'resources/js/assistant/workspace.js', 'resources/css/assistant-workspace.css'];
    foreach ($inputs as $input) {
        $entry = $entries[$input] ?? [];
        $file = $entry['file'] ?? null;
        if (($entry['isEntry'] ?? null) !== true || ! is_string($file)
            || ! str_ends_with($file, '.'.pathinfo($input, PATHINFO_EXTENSION)) || isset($expected[$file])) {
            throw new RuntimeException('Missing or invalid required Vite entry '.$input);
        }
        $expected[$file] = true;
    }
    foreach ($entries as $entry) {
        foreach ([$entry['file'] ?? null, ...($entry['css'] ?? []), ...($entry['assets'] ?? [])] as $name) {
            if (! is_string($name) || ! preg_match('/\Aassets\/[A-Za-z0-9_-][A-Za-z0-9_.-]*\z/', $name)
                || str_ends_with(strtolower($name), '.map')) {
                throw new RuntimeException('Invalid Vite asset path or source map.');
            }
            $expected[$name] = true;
        }
    }
    $digests = [];
    $files = new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::SELF_FIRST) as $file) {
        $path = $file->getPathname();
        $name = substr($path, strlen($directory) + 1);
        if ($name === 'assets' && $file->isDir() && ! $file->isLink()) {
            continue;
        }
        if (! isset($expected[$name]) || $file->isLink() || ! $file->isFile()
            || ($digest = hash_file('sha256', $path)) === false) {
            throw new RuntimeException('Unexpected, linked or unreadable release asset.');
        }
        $digests[$name] = $digest;
    }
    if (array_diff_key($expected, $digests)) {
        throw new RuntimeException('A required Vite asset is missing.');
    }
    ksort($digests, SORT_STRING);

    return hash('sha256', json_encode($digests, JSON_THROW_ON_ERROR));
}

try {
    $options = getopt('', ['write', 'check', 'check-cache', 'expected-code:', 'assets:']);
    $modes = array_values(array_intersect(['write', 'check', 'check-cache'], array_keys($options)));
    $expected = $options['expected-code'] ?? null;
    if (count($modes) !== 1 || ! is_string($expected) || preg_match('/\A[0-9a-f]{40}\z/', $expected) !== 1) {
        throw new RuntimeException('Use --write, --check or --check-cache with --expected-code=<full source SHA>.');
    }
    $root = dirname(__DIR__);
    $git = static function (array $arguments) use ($root): string {
        $process = new Process(['git', '-C', $root, ...$arguments]);
        $process->setTimeout(10)->mustRun();

        return trim($process->getOutput());
    };
    if (! hash_equals($expected, $git(['rev-parse', 'HEAD'])) || $git(['status', '--porcelain', '--untracked-files=no']) !== '') {
        throw new RuntimeException('Release identity requires the expected clean tracked source revision.');
    }
    $version = trim((string) file_get_contents($root.'/VERSION'));
    $manifest = $root.'/public/build/manifest.json';
    if (preg_match('/\Ab[0-9]+\.[0-9]+(?:\.[0-9]+)?\z/', $version) !== 1 || ! is_file($manifest) || is_link($manifest)) {
        throw new RuntimeException('A valid VERSION and built asset manifest are required.');
    }
    $identity = ['version' => $version, 'source_sha' => $expected, 'asset_manifest_sha256' => hash_file('sha256', $manifest)];
    $metadata = $root.'/bootstrap/cache/release.json';
    if (is_link($metadata) || is_link(dirname($metadata))) {
        throw new RuntimeException('Linked release metadata paths are refused.');
    }
    if (isset($options['assets']) && ($modes[0] !== 'check' || ! is_string($options['assets']) || $options['assets'] === '')) {
        throw new RuntimeException('Use --assets=<staged build directory> only with --check.');
    }
    if ($modes[0] === 'write') {
        $receipt = ['schema' => 1, ...$identity, 'asset_tree_sha256' => releaseAssetDigest(dirname($manifest))];
        $temporary = tempnam(dirname($metadata), 'release-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot stage release metadata.');
        }
        try {
            if (file_put_contents($temporary, json_encode($receipt, JSON_THROW_ON_ERROR)."\n") === false
                || ! chmod($temporary, 0644) || ! rename($temporary, $metadata)) {
                throw new RuntimeException('Cannot publish release metadata.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
    if (ReleaseIdentity::read($root.'/VERSION', $metadata) !== $identity) {
        throw new RuntimeException('Release metadata does not match source, VERSION and built assets.');
    }
    $receipt = json_decode((string) file_get_contents($metadata), true, 4, JSON_THROW_ON_ERROR);
    $tree = $receipt['asset_tree_sha256'] ?? null;
    if ($tree !== releaseAssetDigest(dirname($manifest))
        || (isset($options['assets']) && $tree !== releaseAssetDigest(rtrim($options['assets'], '/')))) {
        throw new RuntimeException('Build inventory does not match the qualified release.');
    }
    if ($modes[0] === 'check-cache') {
        $cache = $root.'/bootstrap/cache/config.php';
        $configuration = is_file($cache) && ! is_link($cache) ? require $cache : null;
        if (! is_array($configuration) || ($configuration['release'] ?? null) !== $identity) {
            throw new RuntimeException('Cached release identity is missing or stale.');
        }
    }
    fwrite(STDOUT, 'Release identity verified: '.$version.' '.$expected."\n");
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage()."\n");
    exit(1);
}
