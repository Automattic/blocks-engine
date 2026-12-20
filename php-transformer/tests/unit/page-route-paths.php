<?php
/** URL and artifact paths must use slash-only arithmetic on every host. */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DocumentRootContext;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PageRoute;

$pathCases = array(
    // Input, POSIX directory, POSIX filename (without a suffix argument).
    array('', '', ''),
    array('/', '/', ''),
    array('///', '/', ''),
    array('about', '.', 'about'),
    array('/about', '/', 'about'),
    array('/a/b', '/a', 'b'),
    array('/a/b/', '/a', 'b'),
    array('a///b//c///', 'a///b', 'c'),
    array('//a//b', '//a', 'b'),
    array('//a', '/', 'a'),
    array('a/.././', 'a/..', '.'),
    array('0/index.html', '0', 'index.html'),
    array('C:\\a/b\\c/', 'C:\\a', 'b\\c'),
    array('/caf%C3%A9/é.html', '/caf%C3%A9', 'é.html'),
);
$routeCases = array(
    // Input, parent, ancestors in root-to-leaf order, slug.
    array('/', '/', array(), ''),
    array('/about', '/', array(), 'about'),
    array('/a/b', '/a', array('/a'), 'b'),
    array('/a/b/', '/a', array('/a'), 'b'),
    array('/a/b/c', '/a/b', array('/a', '/a/b'), 'c'),
    array('//a//b///c//', '/a//b', array('/a', '/a//b'), 'c'),
    array('a/b/', '/a', array('/a'), 'b'),
    array('/a\\b', '/', array(), 'a\\b'),
    array('', '/', array(), ''),
);

$failures = array();
$check = static function (string $operation, string $path, mixed $expected, mixed $actual) use (&$failures): void {
    if ( $expected !== $actual ) {
        $failures[] = sprintf('%s(%s): expected %s, got %s', $operation, var_export($path, true), var_export($expected, true), var_export($actual, true));
    }
};
foreach ( $pathCases as [$path, $directory, $filename] ) {
    $check('directory', $path, $directory, ArtifactPath::directory($path));
    $check('filename', $path, $filename, ArtifactPath::filename($path));
}
foreach ( $routeCases as [$path, $parent, $ancestors, $slug] ) {
    $check('parent', $path, $parent, PageRoute::parent($path));
    $check('ancestors', $path, $ancestors, PageRoute::ancestors($path));
    $check('slug', $path, $slug, PageRoute::slug($path));
}

// These files operate on logical paths, not local files. Scan tokens rather
// than comments so the regression guard also works on hosts with POSIX PHP.
$scan = static function (string $name, string $source) use (&$failures): void {
    foreach ( token_get_all($source) as $token ) {
        if ( is_array($token) && in_array($token[0], array(T_STRING, T_NAME_FULLY_QUALIFIED), true)
            && in_array(strtolower(ltrim($token[1], '\\')), array('dirname', 'basename'), true) ) {
            $failures[] = sprintf('%s:%d uses host-dependent %s', $name, $token[2], $token[1]);
        }
    }
};
$src = dirname(__DIR__, 2) . '/src';
$files = array_merge(array($src . '/Path/ArtifactPath.php'), glob($src . '/WordPressSitePlan/*.php') ?: array());
foreach ( $files as $file ) {
    $source = file_get_contents($file);
    if ( false === $source ) {
        $failures[] = 'Could not read ' . $file;
        continue;
    }
    $scan(basename($file), $source);
}
// This route reader is emitted as standalone PHP, not executed by the transformer.
$scan('generated archive links', "<?php\n" . DocumentRootContext::archiveLinks(array(array('route' => array('path' => '/category/news')))));

if ( array() !== $failures ) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}
echo "Page route and artifact path checks passed.\n";
