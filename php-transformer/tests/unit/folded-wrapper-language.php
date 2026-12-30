<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPress\BlockValidityValidator;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RenderMetadataPolicy;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RuntimeAttributesRuntime;

// A wrapper that folds into its only child (#8940) hands the child the `lang`
// and `dir` its content inherited from it, and nothing when it only restated
// what it inherited. The page is `<html lang="en">` with no `dir`.
$text = '<p>One</p><p>Two</p>';
$neutral = static fn (string $wrapper, string $child = ''): string => '<section class="host"><div class="col" ' . $wrapper . '><div class="inner" ' . $child . '>' . $text . '</div></div></section>';
$navy = '.inner{color:navy}';
$band = '.stripe{padding-top:5rem;padding-bottom:5rem}.container{width:100%;max-width:48rem;margin-left:auto;margin-right:auto;padding-left:2rem;padding-right:2rem}';

// name => [css, html, classes of the one folded block, its rendered lang and dir]
$cases = array(
    'neutral child, language'             => array($navy, $neutral('lang="fr"'), 'col inner', array('lang' => 'fr')),
    'neutral child, direction'            => array($navy, $neutral('dir="rtl"'), 'col inner', array('dir' => 'rtl')),
    'neutral child, both'                 => array($navy, $neutral('lang="ar" dir="rtl"'), 'col inner', array('lang' => 'ar', 'dir' => 'rtl')),
    'painted wrapper around a paragraph'  => array('.col{padding:20px;background:#eee}p{margin:0}', '<section class="host"><p>x</p><div class="col" lang="fr"><p class="inner">One</p></div></section>', 'col inner', array('lang' => 'fr')),
    'wrapper without a class'             => array('.inner{padding:10px;background:#eee}', '<section class="host"><p>x</p><div lang="fr"><div class="inner">' . $text . '</div></div></section>', 'inner', array('lang' => 'fr')),
    'padding band'                        => array($band, '<section class="stripe" lang="fr"><div class="container"><h2>Q</h2>' . $text . '</div></section>', 'stripe container', array('lang' => 'fr')),
    'unwrapped figure'                    => array('figure{margin:0}', '<figure lang="fr"><div class="inner">' . $text . '</div></figure>', 'inner', array('lang' => 'fr')),
    'child sets its own'                  => array($navy, $neutral('lang="fr" dir="rtl"', 'lang="de" dir="ltr"'), 'col inner', array('lang' => 'de', 'dir' => 'ltr')),
    'child returns to the page language'  => array($navy, $neutral('lang="fr"', 'lang="en"'), 'col inner', array('lang' => 'en')),
    'back to the page language inside another' => array($navy, '<div class="outer" lang="fr"><p>x</p>' . $neutral('lang="en"') . '</div>', 'col inner', array('lang' => 'en')),
    // Unchanged: nothing to carry.
    'no attribute'                        => array($navy, $neutral(''), 'col inner', array()),
    'restated language'                   => array($navy, $neutral('lang="en"'), 'col inner', array()),
    'restated language, other case'       => array($navy, $neutral('lang="EN"'), 'col inner', array()),
    'restated direction'                  => array($navy, $neutral('dir="ltr"'), 'col inner', array()),
    'invalid direction'                   => array($navy, $neutral('dir="sideways"'), 'col inner', array()),
);

// The shipped render filter runs on each folded block, with a minimal
// stand-in for the WordPress HTML API.
class WP_HTML_Tag_Processor
{
    private DOMDocument $dom;
    private ?DOMElement $root = null;
    public function __construct(string $html)
    {
        $this->dom = new DOMDocument();
        @$this->dom->loadHTML('<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>');
    }
    public function next_tag(): bool
    {
        $this->root = $this->dom->getElementsByTagName('body')->item(0)->firstElementChild;
        return null !== $this->root;
    }
    public function get_attribute(string $name): ?string { return $this->root->hasAttribute($name) ? $this->root->getAttribute($name) : null; }
    public function set_attribute(string $name, string|bool $value): void { $this->root->setAttribute($name, true === $value ? '' : $value); }
    public function get_updated_html(): string { return $this->dom->saveHTML($this->root); }
}
function add_filter(string $hook, callable $callback, int $priority, int $arguments): void { $GLOBALS['foldedLanguageFilter'] = $callback; }
function safecss_filter_attr(string $value): string { return $value; }
eval(RenderMetadataPolicy::source() . RuntimeAttributesRuntime::source());

$find = static function (array $blocks, array $classes) use (&$find): ?array {
    foreach ($blocks as $block) {
        if (array() === array_diff($classes, explode(' ', (string) ($block['attrs']['className'] ?? '')))) return $block;
        $found = $find($block['innerBlocks'] ?? array(), $classes);
        if (null !== $found) return $found;
    }
    return null;
};

$failures = array();
foreach ($cases as $name => [$css, $body, $classes, $expected]) {
    $html = '<!doctype html><html lang="en"><head><title>t</title><style>' . $css . '</style></head><body><main><h1>T</h1>' . $body . '<p>End</p></main></body></html>';
    $saved = (string) (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['serialized_blocks'];
    $blocks = (new Runtime())->parseBlocks($saved);
    if ('pass' !== (new BlockValidityValidator())->validateBlocks($blocks)['status']) $failures[] = $name . ': invalid blocks';
    $block = $find($blocks, explode(' ', $classes));
    if (null === $block) {
        $failures[] = $name . ': the wrapper did not fold into one block with classes "' . $classes . '"';
        continue;
    }
    preg_match('/^\s*<[^>]*>/', $GLOBALS['foldedLanguageFilter']($block['innerHTML'], $block), $root);
    $actual = array();
    foreach (array('lang', 'dir') as $attribute) {
        if (preg_match('/\s' . $attribute . '="([^"]*)"/', $root[0] ?? '', $match)) $actual[$attribute] = $match[1];
    }
    if ($expected !== $actual) $failures[] = $name . ': rendered ' . json_encode($actual) . ', expected ' . json_encode($expected);
}

if (array() !== $failures) {
    fwrite(STDERR, "Folded wrapper language FAILED:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo 'Folded wrapper language: ' . count($cases) . " cases passed\n";
