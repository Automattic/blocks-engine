<?php
declare(strict_types=1);

$node = trim((string) shell_exec('command -v node'));
if ( '' === $node ) {
    fwrite(STDOUT, "Skipping editor asset syntax checks: Node.js is not available.\n");
    exit(0);
}

$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
    dirname(__DIR__, 2) . '/resources/editor',
    FilesystemIterator::SKIP_DOTS
));
foreach ( $files as $file ) {
    if ( ! $file->isFile() || 'js' !== $file->getExtension() ) {
        continue;
    }
    passthru(escapeshellarg($node) . ' --check ' . escapeshellarg($file->getPathname()), $status);
    if ( 0 !== $status ) {
        throw new RuntimeException('Editor asset syntax check failed: ' . $file->getPathname());
    }
}

fwrite(STDOUT, "Editor asset syntax checks passed.\n");
