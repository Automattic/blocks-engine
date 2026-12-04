<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = 0;
$case = '';
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$case): void {
    if (!$condition) {
        ++$failures;
        fwrite(STDERR, 'FAIL [' . $case . ']: ' . $message . ('' !== $detail ? "\n" . substr($detail, 0, 1600) : '') . PHP_EOL);
    }
};

// A burger opens a captured dialog whose painted drawer wraps a carrier <nav>.
// The dialog is the native overlay: Core's opener binds to it, the drawer
// paint and the glyph's collapsed-state fill carry over, and the capture's
// hidden closer does not survive beside Core's own close button.
$html = (string) file_get_contents(__DIR__ . '/fixtures/captured-dialog-navigation-overlay.html');
$expectOverlay = static function (array $result) use ($assert): void {
    $markup = (string) ($result['serialized_blocks'] ?? '');
    $css = str_replace('\\/', '/', (string) json_encode($result, JSON_UNESCAPED_SLASHES));
    preg_match_all('/<!-- wp:navigation (\{.*?\}) -->/', $markup, $matches);
    $navigations = array_map(static fn (string $json): array => (array) json_decode($json, true), $matches[1]);
    $modes = array_map(static fn (array $attrs): string => (string) ($attrs['overlayMenu'] ?? ''), $navigations);
    sort($modes);
    if (array('mobile', 'never') !== $modes) {
        $assert(false, 'expected the desktop bar plus one native mobile overlay, got [' . implode(',', $modes) . '].');
        return;
    }
    $overlay = current(array_filter($navigations, static fn (array $attrs): bool => 'mobile' === ($attrs['overlayMenu'] ?? '')));
    if ('#fdfdfd' !== ($overlay['customOverlayBackgroundColor'] ?? null)) {
        $assert(false, 'the overlay must take the drawer paint, got ' . json_encode($overlay['customOverlayBackgroundColor'] ?? null) . '.');
    }
    if (!preg_match('/blocks-engine-native-navigation-toggle-([a-f0-9]+)/', (string) ($overlay['className'] ?? ''), $toggle)
        || !preg_match('/' . $toggle[0] . '>\.wp-block-navigation__responsive-container-open>svg\{fill:#ffffff!important/', $css)) {
        $assert(false, 'the opener glyph must keep its collapsed-viewport fill.');
    }
    if (str_contains($markup, '<button') || str_contains($markup, 'capture-dialog')) {
        $assert(false, 'no capture dialog control may survive beside the native overlay.');
    }
    foreach (array('One', 'Two', 'Three') as $label) {
        if (2 !== substr_count($markup, '"label":"' . $label . '"')) {
            $assert(false, 'both navigations must keep ' . $label . '.');
        }
    }
};

/**
 * The same captured dialog on many routes (a product page's size picker, a
 * newsletter popup) keeps one identity, so the routes can share a template.
 * Two dialogs in one route still stay apart.
 */
$picker = static fn (string $key, string $label): string => '<div class="picker"><button type="button" aria-expanded="false" aria-controls="' . $key . '" data-blocks-engine-capture-dialog-trigger="' . $key . '">' . $label . '</button>'
    . '<dialog class="panel data-blocks-engine-capture-dialog data-blocks-engine-capture-dropdown" id="' . $key . '" data-blocks-engine-capture-dialog-panel="' . $key . '"><p>Choose your size.</p><p>Runs true to size.</p></dialog></div>';
$page = static fn (string $title, string $pickers): string => '<main><h1>' . $title . '</h1><p>' . $title . ' details.</p>' . $pickers . '</main>';
$pickerPages = array(
    'index.html' => $page('Boating tee', $picker('size', 'Size')) . '<a href="disc.html">Disc</a>',
    'disc.html' => $page('Disc golf tee', $picker('size', 'Size')),
    'both.html' => $page('Two pickers', $picker('size', 'Size') . $picker('color', 'Color')),
);

// A deep repeated-content component (two copies of one post) whose first copy
// has a captured dropdown trigger. The trigger owns only its bounded panel, so
// it must not turn the whole component into one generated raw-HTML block.
$copy = static function (string $suffix, bool $withMenu, string $metaAttributes = ''): string {
    $menu = $withMenu
        ? '<div class="actions"><button type="button" id="more-' . $suffix . '" aria-haspopup="menu" aria-expanded="false" aria-label="More actions" data-blocks-engine-capture-dialog-trigger="panel-' . $suffix . '" aria-controls="panel-' . $suffix . '"><svg width="19" viewBox="0 0 19 19" aria-hidden="true"><circle cx="9" cy="9" r="2"></circle></svg></button>'
            . '<div class="capture-dialog" role="dialog" hidden id="panel-' . $suffix . '" data-blocks-engine-capture-dialog-panel="panel-' . $suffix . '"><div role="menu" aria-labelledby="more-' . $suffix . '"><button role="menuitem" type="button">Share</button></div></div></div>'
        : '';
    return '<div class="copy"><article class="post"><div class="post-header"><div class="meta"' . $metaAttributes . '><span>Author Name</span><span>June 1</span></div>' . $menu . '</div>'
        . '<h1>Post title</h1><p>First paragraph of the post body.</p><p>Second paragraph of the post body.</p></article></div>';
};
$post = static function (string $script, string $metaAttributes = '') use ($copy): array {
    $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Post</title></head><body>'
        . str_repeat('<div class="wrap">', 14) . '<div class="post-widget">' . $copy('a', true, $metaAttributes) . $copy('b', false) . '</div>' . str_repeat('</div>', 14)
        . '<script>' . $script . '</script></body></html>';
    return array('index.html' => $html);
};
$dialogScript = 'document.querySelectorAll("[data-blocks-engine-capture-dialog-trigger]").forEach(function(t){t.addEventListener("click",function(){var p=document.getElementById(t.getAttribute("aria-controls"));p.hidden=!p.hidden;});});';
$postOptions = array('block_namespace' => 'neutral', 'site_slug' => 'post');
$cases = array(
    array('navigation overlay with runtime', array(array('path' => 'index.html', 'content' => $html)), array('entrypoint' => 'index.html'), $expectOverlay),
    array('navigation overlay without runtime', array(array('path' => 'index.html', 'content' => preg_replace('/<script\b[^>]*>.*?<\/script>/s', '', $html))), array('entrypoint' => 'index.html'), $expectOverlay),
    array('route-independent picker identity', $pickerPages, array('entrypoint' => 'index.html'), static function (array $result) use ($assert): void {
        $ids = array();
        foreach ($result['source_reports']['wordpress_site_plan']['pages'] as $row) {
            preg_match_all('/blocks-engine-dialog-[0-9a-f]{16}\b/', (string) ($row['canonical_block_markup'] ?? ''), $found);
            $ids[$row['source_path']] = array_values(array_unique($found[0]));
        }
        $assert(1 === count($ids['index.html'] ?? array()) && ($ids['index.html'] ?? null) === ($ids['disc.html'] ?? null), 'The same dialog on two routes keeps one identity: ' . json_encode($ids));
        $assert(2 === count($ids['both.html'] ?? array()), 'Two dialogs on one route keep distinct identities: ' . json_encode($ids));
    }),
    array('dialog-owned trigger in repeated posts', $post($dialogScript), $postOptions, static function (array $result) use ($assert): void {
        $markup = $result['serialized_blocks'];
        $assert(! preg_match('~/(?:gallery|collection)-[0-9a-f]{64}~', $markup), 'A captured dialog trigger must not turn its host component into a generated raw-HTML block.');
        $assert(! str_contains(json_encode($result), 'generated_component_non_native_items'), 'The component lowers natively.');
        $assert(4 === preg_match_all('/<!-- wp:paragraph\b[^>]*-->\s*<p[^>]*>(?:First|Second) paragraph/', $markup), 'Post paragraphs in both copies are core/paragraph blocks.');
        $assert(2 === preg_match_all('/<!-- wp:heading\b/', $markup), 'Post titles in both copies are core/heading blocks.');
        $assert(str_contains($markup, 'data-blocks-engine-capture-dialog-trigger="panel-a"') && str_contains($markup, 'aria-controls="panel-a"'), 'The trigger keeps its dialog binding.');
        $assert(str_contains($markup, 'id="panel-a"') && str_contains($markup, 'data-blocks-engine-capture-dialog-panel="panel-a"') && str_contains($markup, 'Share'), 'The captured panel and its item are kept.');
    }),
    array('non-dialog runtime control in repeated posts', $post($dialogScript . 'document.querySelectorAll("[data-counter]").forEach(function(c){c.addEventListener("click",function(){c.hidden=true;});});', ' data-counter'), $postOptions, static function (array $result) use ($assert): void {
        $assert((bool) preg_match('~/(?:gallery|collection)-[0-9a-f]{64}~', $result['serialized_blocks']), 'A non-dialog runtime target still keeps the component generated.');
    }),
);

$compiler = new ArtifactCompiler();
foreach ($cases as [$case, $files, $options, $expect]) {
    $expect($compiler->compile($options + array('files' => $files))->toArray());
}

if (0 !== $failures) {
    exit(1);
}
echo "captured-dialog-publishing: ok\n";
