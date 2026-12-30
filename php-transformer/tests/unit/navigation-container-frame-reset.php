<?php
declare(strict_types=1);

/**
 * WordPress copies a navigation block's classes onto the `nav` and its inner
 * container, so a source rule keyed on one of those classes matches twice.
 * Paint stacks on itself; a frame (padding plus rules) is charged twice and
 * doubles the menu's height. Both must be stated once.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = 0;
$passes = 0;
$assert = static function (bool $condition, string $message) use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
};

$compile = static function (string $html, string $css): string {
    $result = ( new ArtifactCompiler() )->compile(array(
        'entrypoint' => 'index.html',
        'files' => array( 'index.html' => $html, 'styles.css' => $css ),
    ))->toArray();
    $out = '';
    foreach ( $result['source_reports']['compiled_site']['assets'] ?? array() as $asset ) {
        if ( 'css' === ($asset['kind'] ?? '') ) {
            $out .= (string) ($asset['content'] ?? '');
        }
    }
    return $out;
};

$containerRule = static function (string $css, string $class): string {
    foreach ( explode('}', $css) as $chunk ) {
        if ( preg_match('/\.' . preg_quote($class, '/') . '\)? \.wp-block-navigation__container/', $chunk) ) {
            return trim($chunk) . '}';
        }
    }
    return '';
};

$document = static fn (string $navClass): string => '<!doctype html><html><head><link rel="stylesheet" href="styles.css"></head><body><main>'
    . '<nav class="' . $navClass . '" aria-label="Sections"><a href="#one">One</a><a href="#two">Two</a><a href="#three">Three</a></nav>'
    . '<section id="one"><h2>One</h2><p>First section copy.</p></section>'
    . '<section id="two"><h2>Two</h2><p>Second section copy.</p></section>'
    . '<section id="three"><h2>Three</h2><p>Third section copy.</p></section>'
    . '</main></body></html>';

// A tab-style jump nav states its own gutters and hairlines. The container must
// not charge them a second time.
$framed = $compile(
    $document('jumpnav'),
    '.jumpnav{display:flex;flex-wrap:wrap;gap:0;border-top:1px solid #ddd;border-bottom:1px solid #ddd;padding:0.4rem 0}.jumpnav a{padding:0.35rem 0.85rem;text-decoration:none}'
);
$framedRule = $containerRule($framed, 'jumpnav');
$assert('' !== $framedRule, 'a framed source menu records a container reset');
$assert(str_contains($framedRule, 'padding:0!important'), 'the container reset drops the duplicated menu padding');
$assert(str_contains($framedRule, 'border:0!important'), 'the container reset drops the duplicated menu rules');
$assert(! str_contains($framedRule, 'background:none!important'), 'an unpainted menu records no paint reset');

// Core copies the menu class to its generated list even when the frame
// appears only at a breakpoint.
$compactCss = '.compact-nav{display:flex}@media(max-width:800px){.compact-nav{padding:8px 16px;border-bottom:1px solid}}';
$narrow = $compile($document('compact-nav'), $compactCss);
$assert(
    1 === preg_match('/@media\s*\(max-width:800px\)\{[^{}]*\.compact-nav\) \.wp-block-navigation__container\{padding:0!important;border:0!important\}/', $narrow),
    'only the narrow menu sheds its duplicated padding and border'
);

$authoredList = $compile(
    '<html><head><link rel="stylesheet" href="styles.css"></head><body><nav class="compact-nav"><ul><li><a href="/one">One</a></li><li><a href="/two">Two</a></li></ul></nav></body></html>',
    $compactCss . '.compact-nav ul{padding:6px}'
);
$listRule = $containerRule($authoredList, 'compact-nav');
$assert(
    str_contains($listRule, 'border:0!important') && ! str_contains($listRule, 'padding:0!important'),
    'a distinct source list keeps its own padding and drops only the repeated border'
);

// A menu that spaces itself from the content above it must not push its own
// list down by the same amount.
$spaced = $compile(
    $document('spaced-nav'),
    '.spaced-nav{display:flex;margin-top:2.5rem}.spaced-nav a{padding:0.35rem 0.85rem;text-decoration:none}'
);
$spacedRule = $containerRule($spaced, 'spaced-nav');
$assert(str_contains($spacedRule, 'margin:0!important'), 'a source menu margin is neutralized on the container');
$assert(! str_contains($spacedRule, 'padding:0!important'), 'a margin-only menu records no padding reset');

// Paint-only menus keep the original behavior.
$painted = $compile(
    $document('painted-nav'),
    '.painted-nav{display:flex;background:#123456;border-radius:8px}.painted-nav a{padding:0.5rem 1rem;color:#fff;text-decoration:none}'
);
$paintedRule = $containerRule($painted, 'painted-nav');
$assert(str_contains($paintedRule, 'background:none!important') && str_contains($paintedRule, 'box-shadow:none!important'), 'a painted source menu still records the paint reset');
$assert(! str_contains($paintedRule, 'padding:0!important'), 'a menu without its own frame records no frame reset');

// A menu that states both gets both, in one rule.
$both = $compile(
    $document('chrome-nav'),
    '.chrome-nav{display:flex;background:#fff;border-bottom:2px solid #000;padding:1rem 0}.chrome-nav a{padding:0.5rem 1rem;text-decoration:none}'
);
$bothRule = $containerRule($both, 'chrome-nav');
$assert(str_contains($bothRule, 'background:none!important') && str_contains($bothRule, 'padding:0!important') && str_contains($bothRule, 'border:0!important'), 'a painted and framed menu neutralizes both on the container');
$assert(1 === substr_count($both, '.chrome-nav .wp-block-navigation__container'), 'both resets share one container rule');

// A plain menu that states neither must not gain a reset at all.
$plain = $compile(
    $document('plain-nav'),
    '.plain-nav{display:flex;gap:1rem}.plain-nav a{color:#333;text-decoration:none}'
);
$assert('' === $containerRule($plain, 'plain-nav'), 'a menu that states no paint or frame records no container reset');

// Zero-valued declarations are not a frame.
$reset = $compile(
    $document('reset-nav'),
    '.reset-nav{display:flex;margin:0;padding:0;border:0}.reset-nav a{color:#333;text-decoration:none}'
);
$assert('' === $containerRule($reset, 'reset-nav'), 'zero margin, padding, and border are not treated as a duplicated frame');

// A WordPress-sourced menu carries only core-shaped classes. Its reset is keyed
// through the importer's markers, so it never reaches a navigation the owner
// adds after import.
$core = $compile(
    '<!doctype html><html><head><link rel="stylesheet" href="styles.css"></head><body><header><nav class="wp-block-navigation has-secondary-background-color"><ul><li><a href="/a">Alpha</a></li><li><a href="/b">Beta</a></li></ul></nav></header><main><p>Copy</p></main></body></html>',
    '.has-secondary-background-color{background-color:#eee}'
);
$assert(
    1 === preg_match('/\.wp-block-navigation[.a-z0-9-]*\.blocks-engine-[.a-z0-9-]* \.wp-block-navigation__container\{background:none!important/', $core),
    'a painted core-shaped menu resets its container through importer markers'
);

// The observed academic CV corpus case.
$cvDirectory = dirname(__DIR__, 3) . '/fixtures/websites/31-personal-cv-academic';
$cv = $compile((string) file_get_contents($cvDirectory . '/index.html'), (string) file_get_contents($cvDirectory . '/styles.css'));
$cvRule = $containerRule($cv, 'jumpnav');
$assert(
    str_contains($cvRule, 'padding:0!important')
        && str_contains($cvRule, 'border:0!important')
        && str_contains($cvRule, 'margin:0!important'),
    'academic CV jump nav neutralizes its duplicated frame on the container'
);

if ( 0 < $failures ) {
    fwrite(STDERR, "Navigation container frame reset tests: {$passes} passed, {$failures} FAILED" . PHP_EOL);
    exit(1);
}
fwrite(STDOUT, "Navigation container frame reset tests: {$passes} passed" . PHP_EOL);
