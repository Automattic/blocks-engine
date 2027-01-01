<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A lone page whose header stands inside its opening section, on that
// section's background. The front page keeps it there. The other templates
// have no such section and take the header as a part. A header that stands on
// its own is a part on the front page too.
$templates = static function (string $body): array {
    $html = '<!doctype html><html><head><title>One page</title><style>.hero{height:600px;background:#a9cfe4}.bar{display:flex;padding:20px}</style></head><body>' . $body . '<footer><p>Foot</p></footer></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toWordPressSitePlanView()['wordpress_site_plan'];
    $writes = array_column($plan['writes'], 'payload', 'target_path');
    $page = array_column($plan['pages'], 'canonical_block_markup', 'source_path')['index.html'];

    return array($writes['templates/front-page.html']['data'], $writes['templates/page.html']['data'], $page);
};
$header = '<header class="bar"><a href="/">Shop</a><nav><a href="#a">About</a><a href="#b">Prices</a></nav></header>';
$part = '<!-- wp:template-part {"slug":"header"';
foreach (array(
    'inside the opening section' => array('<main><section class="hero">' . $header . '<h1>Hello</h1></section><section id="a"><p>About us</p></section></main>', true),
    'on its own' => array($header . '<main><section class="hero"><h1>Hello</h1></section><section id="a"><p>About us</p></section></main>', false),
) as $case => [$body, $inPage]) {
    [$front, $other, $page] = $templates($body);
    if ($inPage !== str_contains($page, '<header') || $inPage === str_contains($front, $part)) {
        throw new RuntimeException('A header ' . $case . ' must stand ' . ($inPage ? 'in the page' : 'in the front page template') . ': ' . $front . "\n" . $page);
    }
    if (!str_contains($other, $part)) throw new RuntimeException('Other templates need the header part with a header ' . $case . ': ' . $other);
}
// The same goes for a footer inside the last section, below its content.
$footer = '<footer class="bar"><a href="/">Shop</a><a href="#a">About us</a></footer>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><head><title>One page</title><style>.visit{padding:60px;background:#123;color:#fff}.bar{display:flex;padding:20px}</style></head><body><main><section class="hero">' . $header . '<h1>Hello</h1></section><section id="a"><p>About us</p></section><section class="visit"><div><h2>Visit us</h2><p>Come by</p>' . $footer . '</div></section></main></body></html>')))->toWordPressSitePlanView()['wordpress_site_plan'];
$holders = array_column($plan['pages'], 'canonical_block_markup');
foreach ($plan['writes'] as $write) if (1 === preg_match('#^(?:templates/front-page|parts/)#', $write['target_path'])) $holders[] = $write['payload']['data'];
$sections = array_values(array_filter($holders, static fn(string $markup): bool => 1 === preg_match('/<section[^>]*\bvisit\b/', $markup)));
if (1 !== count($sections) || 1 !== preg_match('/<section[^>]*\bvisit\b.*(?:<footer|"slug":"footer).*<\/section>/s', $sections[0])) throw new RuntimeException('The footer must stand inside its section: ' . implode("\n", $holders));
echo "single page header in hero: passed\n";
