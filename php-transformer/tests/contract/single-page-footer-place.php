<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A lone page whose footer stands inside its closing section, on that section's
// background, or before a call bar, keeps the footer at that place. The other
// templates take it as a part. Otherwise, and when only a closed dialog follows,
// the footer is a part on the front page too.
$footer = '<footer><p>Foot</p></footer>';
$part = '<!-- wp:template-part {"slug":"footer"';
foreach (array(
    'inside the closing section' => array('<main><h1>Hello</h1><section class="visit"><h2>Visit</h2>' . $footer . '</section></main>', true),
    'before a call bar' => array('<main><h1>Hello</h1></main>' . $footer . '<a class="call" href="tel:1">Call us</a>', true),
    'on its own' => array('<main><h1>Hello</h1></main>' . $footer, false),
    'before a dialog' => array('<main><h1>Hello</h1></main>' . $footer . '<dialog id="more"><p>More</p></dialog>', false),
) as $case => [$body, $inPage]) {
    $html = '<!doctype html><html><head><title>One page</title><style>.visit{background:#123;color:#fff;padding:40px}.call{display:block;position:sticky;bottom:0}</style></head><body><header><a href="/">Shop</a></header>' . $body . '</body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toWordPressSitePlanView()['wordpress_site_plan'];
    $writes = array_column($plan['writes'], 'payload', 'target_path');
    $page = array_column($plan['pages'], 'canonical_block_markup', 'source_path')['index.html'];
    $front = $writes['templates/front-page.html']['data'];
    if ($inPage !== str_contains($page, '<footer') || $inPage === str_contains($front, $part)) {
        throw new RuntimeException('A footer ' . $case . ' must stand ' . ($inPage ? 'in the page' : 'in the front page template') . ': ' . $front . "\n" . $page);
    }
    if (!str_contains($writes['templates/page.html']['data'], $part)) throw new RuntimeException('Other templates need the footer part with a footer ' . $case . '.');
}
echo "single page footer place: passed\n";
