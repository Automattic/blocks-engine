<?php
declare(strict_types=1);

/**
 * Shared chrome pairs device variants holding a page landmark by their layout
 * shells. Once it has, a variant shell left in a page or a part becomes the
 * core/group a landmark-free variant gets: same element, device class and
 * generated visibility rule. The shell stays where a group would lose an
 * attribute that is read.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$visibility = '<style data-blocks-engine-capture-device-visibility="">html[data-blocks-engine-capture-selected-document="mobile"] [data-blocks-engine-capture-device-only]:not([data-blocks-engine-capture-device-only="mobile"]),html[data-blocks-engine-capture-selected-document="mobile"] [data-blocks-engine-capture-device-hide~="mobile"],html:not([data-blocks-engine-capture-selected-document="mobile"]) [data-blocks-engine-capture-device-only="mobile"]{display:none!important}</style>';
$pair = static function (string $tag, string $attributes = 'tabindex="-1"', string $landmark = ''): string {
    $html = '';
    foreach (array('phone' => 'device-only', 'desk' => 'device-hide') as $id => $variant) {
        [$open, $close] = '' === $landmark ? array('', '') : array("<{$landmark}>", "</{$landmark}>");
        $html .= "<{$tag} id=\"{$id}\" class=\"bar\" style=\"padding-top:3px\" {$attributes} data-blocks-engine-capture-{$variant}=\"mobile\">{$open}<p>Copy {$id}</p><nav><a href=\"/\">Home</a><a href=\"/about/\">About</a></nav>{$close}</{$tag}>";
    }
    return $html;
};

// Name => [variant pair, whether every route carries it, extra author CSS, extra script, tag of the resulting groups or null for shells].
$rows = array(
    'header pair on one route' => array($pair('header'), false, '', '', 'header'),
    'menu wrapper pair on one route' => array($pair('div'), false, '', '', 'div'),
    'header wrapper pair on one route' => array($pair('div', '', 'header'), false, '', '', 'div'),
    'menu wrapper pair a tag selector marks' => array($pair('div', ''), false, 'body > div:not(.quiet) > p{margin-top:1px}div:not(.quiet) > nav{margin-top:2px}', '', 'div'),
    'empty header pair on one route' => array((string) preg_replace('~<p>.*?</nav>~', '', $pair('header')), false, '', '', 'header'),
    'header wrapper pair on every route' => array($pair('div', '', 'header'), true, '', '', 'div'),
    'stylesheet selects the attribute' => array($pair('header', 'data-state="open"'), false, '.bar[data-state="open"]{color:red}', '', null),
    'stylesheet selects another value' => array($pair('header', 'data-state="open"'), false, '.bar[data-state="shut"]{color:red}', '', 'header'),
    'generated content of another value' => array($pair('header', 'data-state="open"'), false, '.bar:not(.quiet) [data-state=shut] .link:before{content:""}[data-state="shut"]::after{content:""}', '', 'header'),
    'content reads custom properties of the wrapper' => array(str_replace('style="padding-top:3px"', 'style="--padding: undefinedpx;--content-size: 940px;padding-top:3px"', $pair('header')), false, '.bar>p{max-width:var(--content-size)}', '', 'header'),
    'generated content selects the attribute' => array($pair('header', 'data-state="open"'), false, '.bar[data-state="open"]::before{content:"o"}', '', null),
    'focus style excludes the header' => array($pair('header'), false, 'body :not(.quiet):not([tabindex="-1"]):focus{outline:2px solid}body :is(button,header):not(:where(.bar) > :where(.link)):not([tabindex="-1"]):focus-visible:not(:is(#phone,#other) *){outline:2px solid}', '', 'header'),
    'focus style selects the header' => array($pair('header'), false, '.bar[tabindex="-1"]:focus{outline:2px solid}', '', null),
    'focus style excludes another tabindex' => array($pair('header'), false, '.bar:not([tabindex="0"]):not([tabindex="-1"] *):focus-visible{outline:2px solid}', '', null),
    'resting style excludes the header' => array($pair('header'), false, '.bar:not([tabindex="-1"]){color:red}', '', null),
    'escaped focus class excludes the header' => array($pair('header'), false, '.bar:not(.a\\:focus):not([tabindex="-1"]){color:red}', '', null),
    'script focuses the header' => array($pair('header'), false, '', 'document.getElementById("phone").focus();document.getElementById("desk").focus();', null),
    'dialog with an attribute outside the control box contract' => array($pair('div', 'role="dialog" aria-modal="true" tabindex="-1" lang="fr"'), false, '', '', null),
);

$failures = array();
foreach ($rows as $name => [$chrome, $everywhere, $authorCss, $script, $tag]) {
    $files = array();
    foreach (array('index.html' => 'Home', 'about/index.html' => 'About', 'team/index.html' => 'Team') as $path => $title) {
        $body = $everywhere || 'about/index.html' === $path ? $chrome . ('' === $script ? '' : "<script>{$script}</script>") : '';
        $files[$path] = "<!doctype html><html><head><title>{$title}</title>{$visibility}<style>.bar{padding:8px;display:flex}{$authorCss}</style></head><body>{$body}<main><h1>{$title}</h1><p>Text of {$title}</p></main></body></html>";
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    $pages = implode("\n", array_column($plan['pages'], 'canonical_block_markup'));
    $parts = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => str_contains((string) $part['canonical_block_markup'], 'Copy phone')));
    $check = static function (bool $condition, string $message) use (&$failures, $name): void {
        if (!$condition) $failures[] = "{$name}: {$message}";
    };
    if ($everywhere) {
        $check(1 === count($parts) && 'header' === $parts[0]['area'] && 'shared_shell' === ($parts[0]['placement']['kind'] ?? null), 'expected one shared header part.');
        $check(!str_contains($pages, 'Copy phone') && !str_contains($pages, 'Copy desk'), 'a page still inlines the shared pair.');
    }
    $markup = $everywhere ? implode("\n", array_column($parts, 'canonical_block_markup')) : $pages;
    if (null === $tag) {
        $check(2 === substr_count($markup, '<!-- wp:custom/layout-shell '), 'both variants must keep their shells.');
        continue;
    }
    $check(!str_contains($markup, '/layout-shell '), 'a layout shell remains.');
    // The rules must reach the document that renders the pair.
    $css = implode("\n", array_column(array_filter($plan['assets'], static fn(array $asset): bool => 'css' === $asset['kind'] && array() !== array_filter($asset['scopes'] ?? array(), static fn(array $scope): bool => 'global' === $scope['kind'] || (!$everywhere && 'about/index.html' === ($scope['source_path'] ?? null)))), 'content'));
    foreach (array('phone' => array('blocks-engine-device-only-mobile', 'html:not([data-blocks-engine-capture-selected-document]) .'), 'desk' => array('blocks-engine-device-hide-mobile', 'html[data-blocks-engine-capture-selected-document="mobile"] .')) as $id => [$class, $gate]) {
        $opening = 1 === preg_match('/<!-- wp:group \{[^\n]*?\} -->\s*(<' . $tag . '\b[^>]*\bid="' . $id . '"[^>]*>)/', $markup, $match) ? $match[1] : '';
        $check(1 === preg_match('/class="(?=[^"]*\bwp-block-group\b)(?=[^"]*\bbar\b)[^"]*\b' . $class . '\b/', $opening), "#{$id} is not a {$tag} group with its own class and {$class}.");
        if (str_contains($authorCss, 'margin-top:1px')) $check(1 === preg_match('/\bblocks-engine-(?:source-div|attribute)-[a-f0-9]{12}-\d+/', $opening, $marker) && str_contains($css, $marker[0]), "#{$id} lost the class its author rule selects by.");
        $check(1 === preg_match('/style="[^"]*padding-top:/', $opening), "#{$id} lost its inline style.");
        // Custom properties have no block attribute: a rule on a class of the group states them.
        if (str_contains($chrome, '--content-size')) {
            $carrier = 1 === preg_match('/\bblocks-engine-device-variant-properties-[a-f0-9]{12}\b/', $opening, $carried) ? $carried[0] : 'none';
            $check(1 === preg_match('/\.' . $carrier . ':not\((?:#be-i-0)+\)\{[^}]*--padding:\s*undefinedpx;[^}]*--content-size:\s*940px/', $css), "#{$id} lost the custom properties of its style attribute.");
        }
        $check(1 === preg_match('/' . preg_quote($gate . $class, '/') . '[^{}]*\{\s*display\s*:\s*none/', $css), "no visibility rule reaches .{$class}.");
    }
    $check(!str_contains($css, '[class*="blocks-engine-'), 'generated CSS matches a class substring.');
}

if (array() !== $failures) {
    fwrite(STDERR, "Device variant shell in page contract failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "Device variant shells left after chrome pairing are native groups.\n";
