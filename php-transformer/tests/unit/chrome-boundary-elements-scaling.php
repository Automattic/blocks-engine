<?php
/**
 * Shared-footer chrome identity matches marker selector arms against the
 * elements of one page copy between its `engine-chrome-start` and
 * `engine-chrome-end` boundary comments. The XPath
 * `//*[preceding::comment()[...] and following::comment()[...]]` scans the
 * document on both axes for every element, quadratic in the page: seconds per
 * call on a captured page with expanded menu dialogs, once per footer tail
 * and page.
 *
 * The contract: the same elements in document order, in time linear in the
 * page.
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ShellCandidateDiscovery;

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    ++$assertions;
    if (! $condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$document = static fn (string $markup): DOMDocument => HtmlSerialization::parseDocument('<html><body>' . $markup . '</body></html>');
$paths = static fn (iterable $elements): array => array_map(static fn (DOMElement $element): string => (string) $element->getNodePath(), is_array($elements) ? $elements : iterator_to_array($elements));
$xpath = static fn (DOMDocument $document): array => $paths((new DOMXPath($document))->query('//*[preceding::comment()[.="engine-chrome-start"] and following::comment()[.="engine-chrome-end"]]'));

// Each case's elements are the XPath's: an element needs a start comment
// before it and an end comment after its subtree, never inside it.
foreach (array(
    'tail run' => '<main><p>Page</p></main><footer><div class="a"><span>A</span></div><!--engine-chrome-start--><div class="b"><span>B</span><em>C</em></div><p>D</p><!--engine-chrome-end--><p>After</p></footer>',
    'boundaries at different depths' => '<div><!--engine-chrome-start--><p>A</p></div><section><b>B</b></section><div><i>C</i><!--engine-chrome-end--><u>D</u></div>',
    'end inside an element' => '<!--engine-chrome-start--><div><p>A</p><!--engine-chrome-end--></div><p>B</p>',
    'several pairs' => '<!--engine-chrome-start--><p>A</p><!--engine-chrome-end--><p>B</p><!--engine-chrome-start--><p>C</p><!--engine-chrome-end--><p>D</p>',
    'other comments' => '<!-- engine-chrome-start --><p>A</p><!--wp:paragraph--><!--engine-chrome-start--><p>B</p><!--engine-chrome-end-->',
    'no start' => '<p>A</p><!--engine-chrome-end--><p>B</p>',
    'no end' => '<!--engine-chrome-start--><p>A</p>',
) as $case => $markup) {
    $parsed = $document($markup);
    $assert($xpath($parsed) === $paths(ShellCandidateDiscovery::chromeBoundaryElements($parsed)), "Boundary elements match the XPath: {$case}.");
}

// A page of nested sections with the footer tail run marked in the middle.
$page = static function (int $sections): string {
    $section = '<section class="s"><div class="row"><h2>Title</h2><p>Copy <a href="/x">link</a></p><ul><li>One</li><li>Two</li></ul></div></section>';
    $half = intdiv($sections, 2);
    return '<main>' . str_repeat($section, $half) . '</main><footer><!--engine-chrome-start-->' . str_repeat($section, 2) . '<!--engine-chrome-end--></footer><aside>' . str_repeat($section, $sections - $half) . '</aside>';
};
$small = $document($page(250));
$large = $document($page(1000));
$assert(16 === count(ShellCandidateDiscovery::chromeBoundaryElements($large)), 'The marked tail run holds its two sections.');
// Alternate the pages: timed in separate windows, a busy host can slow all
// samples of one page and none of the other.
$smallMs = $largeMs = INF;
for ($run = 0; $run < 10; ++$run) {
    $start = hrtime(true);
    ShellCandidateDiscovery::chromeBoundaryElements($small);
    $between = hrtime(true);
    ShellCandidateDiscovery::chromeBoundaryElements($large);
    $smallMs = min($smallMs, ($between - $start) / 1e6);
    $largeMs = min($largeMs, (hrtime(true) - $between) / 1e6);
}
// Four times the page: linear work grows about fourfold, the XPath's sixteenfold.
$assert($largeMs < max(1.0, $smallMs) * 8, sprintf('Boundary elements scale linearly (%.2f ms for %d elements, %.2f ms for %d).', $smallMs, $small->getElementsByTagName('*')->length, $largeMs, $large->getElementsByTagName('*')->length));

echo "chrome-boundary-elements-scaling: {$assertions} assertions passed\n";
