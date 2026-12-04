<?php
declare(strict_types=1);

/**
 * A brand-plus-menu `<nav>` keeps one row on a phone, as the source does
 * (Automattic/blocks-engine#7859).
 *
 * `nav{display:flex}` beside `.nav-links{display:flex;gap:20px}` with
 * `@media(max-width:700px){.nav-links{gap:8px}}` imports as a brand carrier
 * group holding a core/navigation. In WordPress two core layout rules then
 * beat the source:
 *
 * - core's `.is-layout-flex{flex-wrap:wrap}` wraps the carrier row, because
 *   the source's `nowrap` is the initial value and nothing restates it; the
 *   carrier must say `flexWrap: nowrap`, which core renders on its container;
 * - the menu's `gap:20px` becomes `style.spacing.blockGap`, which core prints
 *   as `.wp-container-core-navigation-is-layout-<hash>{gap:20px}` (one class).
 *   The breakpoint gap must reach the same navigation block with more than one
 *   class inside its media query, or the container rule keeps 20px on phones.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;

$failures = 0;
$passes = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ('' !== $detail ? ' - ' . $detail : '') . PHP_EOL);
};

$page = static fn (string $extraCss = ''): string => '<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><style>'
    . 'body{margin:0;font-family:sans-serif}'
    . 'nav{position:sticky;top:0;background:#4a2e10;display:flex;align-items:center;justify-content:space-between;padding:10px 28px}'
    . '.nav-logo{display:flex;align-items:center;gap:10px;font-size:1.35rem;color:#e8c86b;text-decoration:none}'
    . '.nav-logo img{width:46px;height:46px;object-fit:contain}'
    . '.nav-links{display:flex;gap:20px;list-style:none;margin:0;padding:0}'
    . '.nav-links a{color:#f5e9b8;text-decoration:none;font-weight:700;font-size:.9rem;padding:5px 13px}'
    . '@media(max-width:700px){nav{padding:8px 14px}.nav-links{gap:8px}.nav-links a{padding:4px 8px;font-size:.8rem}}'
    . $extraCss
    . '</style></head><body>'
    . '<nav><a class="nav-logo" href="#"><img src="logo.png" alt="Mascot" width="52" height="52"> Now Deals PA</a>'
    . '<ul class="nav-links"><li><a href="#c">Categories</a></li><li><a href="#a">About Us</a></li><li><a href="#s">See Inventory</a></li></ul></nav>'
    . '<main><h1>Title</h1></main></body></html>';

/** @return array{markup: string, css: string} */
$compile = static function (string $html): array {
    $result = ( new ArtifactCompiler() )->compile(array( 'generated_html' => $html ))->toArray();
    $markup = '';
    foreach ( $result['source_reports']['wordpress_site_plan']['template_parts'] ?? array() as $part ) {
        if ( 'header' === ($part['slug'] ?? '') ) {
            $markup = (string) ($part['canonical_block_markup'] ?? '');
        }
    }
    $css = '';
    foreach ( $result['source_reports']['compiled_site']['assets'] ?? array() as $asset ) {
        if ( str_ends_with((string) ($asset['path'] ?? ''), '.css') ) {
            $css .= (string) ($asset['content'] ?? '') . "\n";
        }
    }

    return array( 'markup' => $markup, 'css' => $css );
};

$blockAttrs = static function (string $markup, string $name, string $class): ?array {
    if ( ! preg_match_all('/<!-- wp:' . preg_quote($name, '/') . ' (\{.*?\}) \/?-->/', $markup, $matches) ) {
        return null;
    }
    foreach ( $matches[1] as $json ) {
        $attrs = json_decode($json, true);
        if ( is_array($attrs) && in_array($class, preg_split('/\s+/', (string) ($attrs['className'] ?? '')) ?: array(), true) ) {
            return $attrs;
        }
    }

    return null;
};

/**
 * Rules in `@media(max-width:700px)` blocks: selector => declarations.
 *
 * @return list<array{selector: string, body: string}>
 */
$mediaRules = static function (string $css): array {
    $rules = array();
    $offset = 0;
    while ( 1 === preg_match('/@media\s*\(max-width:\s*700px\)\s*\{/', $css, $match, PREG_OFFSET_CAPTURE, $offset) ) {
        $start = $match[0][1] + strlen($match[0][0]);
        $depth = 1;
        $end = $start;
        for ( $length = strlen($css); $end < $length && 0 < $depth; ++$end ) {
            $depth += '{' === $css[$end] ? 1 : ( '}' === $css[$end] ? -1 : 0 );
        }
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', substr($css, $start, $end - $start - 1), $inner, PREG_SET_ORDER);
        foreach ( $inner as $rule ) {
            foreach ( explode(',', $rule[1]) as $selector ) {
                $rules[] = array( 'selector' => trim($selector), 'body' => $rule[2] );
            }
        }
        $offset = $end;
    }

    return $rules;
};

$compiled = $compile($page());
$carrier = $blockAttrs($compiled['markup'], 'group', 'blocks-engine-brand-navigation-carrier');
$assert(null !== $carrier, 'the brand-plus-menu nav imports as a brand carrier group', $compiled['markup']);
$assert('flex' === ($carrier['layout']['type'] ?? null), 'the carrier keeps the source flex row', (string) json_encode($carrier['layout'] ?? null));
$assert(
    'nowrap' === ($carrier['layout']['flexWrap'] ?? null),
    'the carrier states the source default nowrap so core does not wrap the menu under the brand',
    (string) json_encode($carrier['layout'] ?? null)
);

$navigation = $blockAttrs($compiled['markup'], 'navigation', 'nav-links');
$assert('20px' === ($navigation['style']['spacing']['blockGap'] ?? null), 'the menu keeps its resting gap as blockGap', (string) json_encode($navigation));
$navigationClasses = preg_split('/\s+/', (string) ($navigation['className'] ?? '')) ?: array();
// Core's rendered container rule: `.wp-container-core-navigation-is-layout-<hash>`.
$coreContainer = CssSelectorMatcher::specificityCounts(CssSelectorMatcher::parse('.wp-container-core-navigation-is-layout-0123abcd'));
$winningBreakpointGap = array_values(array_filter(
    $mediaRules($compiled['css']),
    static function (array $rule) use ($navigationClasses, $coreContainer): bool {
        if ( 1 !== preg_match('/(?:^|;)\s*(?:column-)?gap\s*:\s*8px/', $rule['body']) ) {
            return false;
        }
        // The rule addresses the navigation block through its own classes.
        if ( 1 !== preg_match('/\.wp-block-navigation((?:\.[A-Za-z0-9_-]+)+)/', $rule['selector'], $match) ) {
            return false;
        }
        $classes = array_values(array_filter(explode('.', $match[1])));
        if ( array() !== array_diff($classes, $navigationClasses) ) {
            return false;
        }
        $parsed = CssSelectorMatcher::parse($rule['selector']);

        return array_values(CssSelectorMatcher::specificityCounts($parsed)) > array_values($coreContainer);
    }
));
$assert(
    array() !== $winningBreakpointGap,
    'the breakpoint gap reaches the navigation block with more specificity than core\'s container rule',
    (string) json_encode($mediaRules($compiled['css']))
);

// A source that wraps its row, at any viewport, keeps core's wrap.
$wrapping = $compile($page('@media(max-width:500px){nav{flex-wrap:wrap}}'));
$wrappingCarrier = $blockAttrs($wrapping['markup'], 'group', 'blocks-engine-brand-navigation-carrier');
$assert(
    null !== $wrappingCarrier && ! isset($wrappingCarrier['layout']['flexWrap']),
    'a carrier whose source wraps at a breakpoint does not pin nowrap over the author breakpoint',
    (string) json_encode($wrappingCarrier['layout'] ?? null)
);

if ( 0 < $failures ) {
    fwrite(STDERR, "navigation brand carrier mobile row FAILED: {$failures} failed, {$passes} passed\n");
    exit(1);
}
echo "navigation brand carrier mobile row passed: {$passes} assertions\n";
