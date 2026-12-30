<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// Reduced from a Google Sites capture (#4543): one body wrapper holds the
// banner, a per-route header and the page section, and the captured "Site
// actions" menu mounts after it as a hidden panel. The wrapper is the page,
// not header chrome, so every route must keep its own section.
$banner = '<div role="banner"><div class="BuY5Fd"></div><div class="TbNlJb"><div class="E2UJ5"><div class="rFrNMe b7AJhc zKHdkd"><div class="aCsJod"><div><div><div aria-hidden="true">Search this site</div></div><div></div><div></div></div></div><div><div></div></div></div></div></div></div>';
$header = static fn(string $current, string $item, string $class): string => '<header id="atIdViewHeader"><div class="' . $class . '"><div tabindex="0" aria-hidden="true" class="pw1uU"></div><nav role="navigation" id="yuynLe"><a href="/index.html"><span>Kitten Site</span></a><ul><li><div class="PsKE7e IKA38e" aria-current="true"><div class="I35ICb"><a role="link" href="' . $current . '">' . $item . '</a></div></div></li></ul></nav><div class="TxnWlb XPSexb"></div></div></header>';
$panel = '<div role="menu" hidden="" id="data-blocks-engine-capture-dialog-0" data-blocks-engine-capture-dialog-panel="data-blocks-engine-capture-dialog-0"><div><div><span role="menuitem"><div></div><div><div>Report abuse</div></div></span><span role="menuitem"><div></div><div><div>Page details</div></div></span></div></div></div>';
$trigger = '<div role="button" aria-label="Site actions" aria-haspopup="true" aria-expanded="false" id="ow11" data-blocks-engine-capture-dialog-trigger="data-blocks-engine-capture-dialog-0" aria-controls="data-blocks-engine-capture-dialog-0"><div></div><span><span></span></span></div>';
$page = static fn(string $header, string $body): string => '<html><body><div><div><div><div></div>' . $banner . '</div><div><div><div><div></div><div></div></div></div><div></div><div><div>' . $header
    . '<div><section><h1>' . $body . '</h1><p>Unique text for ' . $body . '</p></section></div><div></div><div>' . $trigger . '</div></div></div></div></div></div><div></div>' . $panel . '</body></html>';

$routes = array(
    'index.html' => $page($header('/index.html', 'Home', 'BbxBP G8QRnc'), 'Home'),
    'about/index.html' => $page($header('/about/index.html', 'About', 'BbxBP'), 'About'),
    'faq/index.html' => $page($header('/faq/index.html', 'FAQ', 'BbxBP'), 'FAQ'),
);
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $routes))->toArray();
$plan = (new WordPressSitePlan())->fromResult($result);

$titles = array('index.html' => 'Home', 'about/index.html' => 'About', 'faq/index.html' => 'FAQ');
foreach ($plan['pages'] as $planned) {
    $title = $titles[$planned['source_path']];
    $assert(str_contains($planned['canonical_block_markup'], 'Unique text for ' . $title), $planned['source_path'] . ' must keep its own section content');
}
foreach ($plan['template_parts'] as $part) {
    $assert(!str_contains($part['canonical_block_markup'], 'Unique text for'), 'No template part may absorb route content');
}

// The site wrapper runs from the navigation to the footer and an in-flow
// widget follows it. A route whose content holds no heading is still a page:
// it shares the header instead of offering its whole wrapper as one. A route
// with another menu keeps its own header.
$menu = static fn(string $last): string => '<nav class="bar"><ul><li><a href="/">Home</a></li><li><a href="/prices/">Prices</a></li><li>' . $last . '</li></ul></nav>';
$site = static fn(string $nav, string $body): string => '<html><body><div class="site">' . $nav . '<div class="body"><section>' . $body . '</section><footer><p>Example Studio, 1 Main Street</p></footer></div></div>'
    . '<div class="chat"><p>Need help?</p><a href="tel:1">Call</a></div></body></html>';
$contact = '<a href="/contact/">Contact</a>';
$plan = (new WordPressSitePlan())->fromResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $site($menu($contact), '<h1>Welcome</h1><p>Home copy</p>'),
    'prices/index.html' => $site($menu($contact), '<h1>Prices</h1><p>Price copy</p>'),
    'contact/index.html' => $site($menu($contact), '<p>Write to us</p><p>We answer within a day</p>'),
    'offer/index.html' => $site($menu('<a href="/offer/">Offer</a>'), '<h1>Offer</h1><p>Offer copy</p>'),
)))->toArray());
$headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['slug']));
$sources = $headers[0]['placement']['source_paths'] ?? array();
sort($sources);
$assert(array('contact/index.html', 'index.html', 'prices/index.html') === $sources, 'A route without a heading must share the header, and a different menu must not: ' . json_encode($sources));
$contactPage = array_column($plan['pages'], 'canonical_block_markup', 'source_path')['contact/index.html'];
$assert(!str_contains($contactPage, 'wp:navigation') && str_contains($contactPage, 'We answer within a day'), 'The route must keep its content and drop the inline header');
fwrite(STDOUT, "Trailing hidden panel wrapper shell tests passed\n");
