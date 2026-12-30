<?php
declare(strict_types=1);

/**
 * Two pages share a header whose text colour a page class sets. The site name
 * inherits it (`a{color:inherit}`), so the shared header part must not hold
 * the colour of the page it was built from.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$page = static fn (string $class): string => '<!doctype html><html><head><style>a{color:inherit}.top{color:#fff;background:#333}'
    . '.b .top{color:#222;background:#eee}</style></head><body class="' . $class . '"><header class="top"><a class="logo" href="/">Site name</a>'
    . '<nav><a href="/">One</a> <a href="second.html">Two</a></nav></header><main><h1>Page</h1><p>Text</p></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files'      => array( 'index.html' => $page('a'), 'second.html' => $page('b') ),
))->toArray()['source_reports']['wordpress_site_plan'];

$headers = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => str_contains($part['canonical_block_markup'], 'Site name')));
if ( 1 !== count($headers) || ! preg_match('/<!-- wp:paragraph (\{.*?\}) -->(?=<p[^>]*><a class="logo")/', $headers[0]['canonical_block_markup'], $match) ) {
    fwrite(STDERR, "FAIL shared-header-link-page-colour: both pages share one header with the site name\n");
    exit(1);
}
$attrs = json_decode($match[1], true);
if ( isset($attrs['textColor']) || isset($attrs['style']['color']['text']) ) {
    fwrite(STDERR, 'FAIL shared-header-link-page-colour: the site name keeps one page\'s colour: ' . $match[1] . "\n");
    exit(1);
}
echo "PASS shared-header-link-page-colour\n";
