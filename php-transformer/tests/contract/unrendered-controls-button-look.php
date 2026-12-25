<?php
declare(strict_types=1);

/**
 * Controls the capture observed hidden at every viewport do not vote for the
 * site's button look.
 *
 * Three routes each render one rounded call-to-action. Each also carries a
 * gallery's previous/next arrows that a container style query hides
 * (`@container style(--arrows: off)`), which the static cascade cannot
 * evaluate, so without evidence they read as two rendered square buttons per
 * route. Box-tree evidence shows them `display: none` at every viewport: the
 * capture never rendered them, so they cannot outvote the one button every
 * route renders. The theme's button element then carries that button's
 * corner and padding, as it does for the same routes without the arrows.
 *
 * Without a capture, arrows a plain rule hides with `display: none
 * !important` are hidden at rest, as they are without `!important`.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function ucbl_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "unrendered-controls-button-look: {$message}\n");
        exit(1);
    }
}

$css = 'body{font-family:Georgia,serif;color:#222}'
    . '.cta{display:inline-block;border-radius:24px;padding:0 24px;background:#fff;color:#116dff;font-size:14px;text-decoration:none}'
    . '.arrow{background:none;border:0;padding:0;font:inherit;color:inherit}'
    . '.gallery{container-name:gallery;--arrows:off}'
    . '@container style(--arrows: off){.arrow{display:none!important}}';
$page = static fn (string $name, bool $arrows): string => '<html><head><title>' . $name . '</title><link rel="stylesheet" href="/s.css"></head><body><main>'
    . '<h1>' . $name . '</h1><p>About ' . strtolower($name) . '.</p><a class="cta" href="/contact/">Contact</a>'
    . ($arrows ? '<div class="gallery"><button type="button" class="arrow" data-blocks-engine-node-id="prev">Previous</button>'
        . '<p>A gallery of work.</p><button type="button" class="arrow" data-blocks-engine-node-id="next">Next</button></div>' : '')
    . '</main></body></html>';
$hidden = array('box' => array(0, 0, 0, 0), 'styles' => array('display' => 'none'));
$compile = static function (bool $arrows, ?array $nodes, string $sheet = '') use ($css, $page): array {
    $files = array(array('path' => 's.css', 'kind' => 'css', 'content' => '' === $sheet ? $css : $sheet));
    foreach (array('index.html' => 'Home', 'about/index.html' => 'About', 'work/index.html' => 'Work') as $path => $name) {
        $html = $page($name, $arrows);
        $files[] = array('path' => $path, 'kind' => 'html', 'content' => $html);
        if (null !== $nodes) $files[] = box_tree_fixture_sidecar($path, $html, $nodes, 'box-tree/' . str_replace('/', '-', $path) . '.json');
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    foreach ($plan['writes'] as $write) {
        if ('theme.json' === $write['target_path']) return json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR)['styles']['elements']['button'] ?? array();
    }
    return array();
};

$reference = $compile(false, null);
ucbl_assert('24px' === ($reference['border']['radius'] ?? null), 'the call-to-action alone defines the button element: ' . json_encode($reference));

$withArrows = $compile(true, array('prev' => $hidden, 'next' => $hidden));
ucbl_assert('24px' === ($withArrows['border']['radius'] ?? null), 'controls the capture never rendered must not outvote the rendered button look: ' . json_encode($withArrows));
ucbl_assert(($reference['spacing']['padding'] ?? null) === ($withArrows['spacing']['padding'] ?? null), 'the rendered button padding stays the element padding: ' . json_encode($withArrows));

$important = $compile(true, null, str_replace('@container style(--arrows: off){.arrow{display:none!important}}', '.arrow{display:none !important}', $css));
ucbl_assert('24px' === ($important['border']['radius'] ?? null), 'controls hidden by an important display:none do not vote: ' . json_encode($important));

// A control shown only once focused (a skip link) states no button colours.
$revealed = $compile(false, null, $css . '.cta{position:absolute;opacity:0}.cta:focus{opacity:1}');
ucbl_assert(isset($reference['color']) && ! isset($revealed['color']), 'a control hidden until focused does not colour the button element: ' . json_encode($revealed));

echo "unrendered-controls-button-look: ok\n";
