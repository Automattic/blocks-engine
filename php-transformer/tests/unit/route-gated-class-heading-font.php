<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DesignSystem;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PresetBinding;

// A Tailwind page sets its display face with `h1,h2,h3,.font-display` and
// a `.font-display` utility, which its headings also carry. Global Styles
// owns the heading face, so on headings the class rule must yield it
// (`:not(:where(h1,…))`), or a heading font edit never reaches them.
// Route-variant projection respells the class rule: gated to some routes by
// a root class, as a suffix or as the root ancestor of an `:is()` beside its
// engine subject twin. And the capture's match table compiled the page's
// `button{font-family:inherit}` reset to a class that no emitted block
// carries, because the blocks it matched dropped it. That class reaches no
// heading, so it must not stop the yield.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$usage = array('index.html' => array(
    'schema' => DesignSystem::USAGE_SCHEMA,
    'text' => array(array('color' => '#111111', 'weight' => 100, 'count' => 1)),
));
$system = DesignSystem::fromUsage($usage);
$assert(null !== $system, 'A design system derives');
$theme = array(
    'settings' => array('typography' => array('fontFamilies' => array(
        array('slug' => 'heading', 'fontFamily' => 'Display, sans-serif'),
        array('slug' => 'body', 'fontFamily' => 'Body, sans-serif'),
    ))),
    'styles' => array(
        'typography' => array('fontFamily' => 'var:preset|font-family|body'),
        'elements' => array('heading' => array('typography' => array('fontFamily' => 'var:preset|font-family|heading'))),
    ),
);
$markup = '<!-- wp:heading {"level":1,"className":"font-display"} --><h1 class="wp-block-heading font-display">Title</h1><!-- /wp:heading -->'
    . '<!-- wp:paragraph {"className":"font-display"} --><p class="font-display">Lead</p><!-- /wp:paragraph -->';
$compiledReset = ':where(.be-m-0123456789):not(be-m-0123456789){font-family:inherit}';
$suffixGate = '.font-display:where(:root.be-rs-1a2b3c4d,:root.be-rs-1a2b3c4d *)';
$ancestorGate = ':where(:root:is(.be-r-5e6f7a8b)) :is(.font-display:not(:where(.blocks-engine-role-richtext)),:where(.blocks-engine-role-richtext.blocks-engine-subject.blocks-engine-subject-class-0123456789ab):not(.be-c-0))';
$css = $compiledReset . $suffixGate . '{font-family:Display,sans-serif}' . $ancestorGate . '{font-family:Display,sans-serif}';
$binding = new PresetBinding($system, array(array('kind' => 'css', 'content' => $css)), $usage, array($markup));
$binding->useThemeDefaults($theme);
$bound = $binding->bindStylesheet($css);
foreach (array('route-set suffix' => $suffixGate, 'route ancestor' => $ancestorGate) as $label => $arm) {
    $assert(str_contains($bound, $arm . ':not(:where(h1,h2,h3,h4,h5,h6))'), 'The ' . $label . ' class arm yields the heading face to Global Styles: ' . $bound);
}

// A compiled class a heading does render still competes.
$rendered = new PresetBinding($system, array(array('kind' => 'css', 'content' => $css)), $usage, array(str_replace('font-display">Title', 'font-display be-m-0123456789">Title', $markup)));
$rendered->useThemeDefaults($theme);
$assert(!str_contains($rendered->bindStylesheet($css), ':not(:where(h1,h2,h3,h4,h5,h6))'), 'A compiled class on a heading keeps the class font');
echo "Route-gated class heading font passed\n";
