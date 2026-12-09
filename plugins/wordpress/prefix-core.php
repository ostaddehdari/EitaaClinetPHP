<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 2) {
    fwrite(STDERR, "Usage: php prefix-core.php <staged core directory>\n");
    exit(2);
}

$directory = $argv[1];
$original = 'Ostaddehdari\\EitaaClient';
$isolated = 'Ostaddehdari\\EitaaDashboard\\Vendor\\EitaaClient';
$manifestPath = $directory . '/composer.json';

try {
    $manifest = json_decode(file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
    if (($manifest['autoload']['psr-4'][$original . '\\'] ?? null) !== 'src/') {
        throw new RuntimeException('Unexpected core Composer autoload configuration.');
    }

    unset($manifest['autoload']['psr-4'][$original . '\\'], $manifest['scripts']);
    $manifest['autoload']['psr-4'][$isolated . '\\'] = 'src/';
    $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    if (file_put_contents($manifestPath, $json) !== strlen($json)) {
        throw new RuntimeException('Could not write bundled Composer metadata.');
    }

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory . '/src', FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $path = $file->getPathname();
        $tokens = token_get_all(file_get_contents($path), TOKEN_PARSE);
        $code = '';
        foreach ($tokens as $token) {
            if (!is_array($token)) {
                $code .= $token;
                continue;
            }

            [$type, $text] = $token;
            if ($type === T_NAME_QUALIFIED || $type === T_NAME_FULLY_QUALIFIED) {
                $absolute = $type === T_NAME_FULLY_QUALIFIED ? '\\' : '';
                $name = ltrim($text, '\\');
                if ($name === $original || str_starts_with($name, $original . '\\')) {
                    $text = $absolute . $isolated . substr($name, strlen($original));
                }
            }
            $code .= $text;
        }
        if (file_put_contents($path, $code) !== strlen($code)) {
            throw new RuntimeException('Could not write bundled core classes.');
        }
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
