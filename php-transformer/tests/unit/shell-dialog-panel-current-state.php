<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
// The neutral two-route reduced fixture from #6260, including desktop links,
// live mobile links, and the captured mobile panel on the burger trigger.
// Background + padding are the minimal button signals: without current-run
// recognition these links become core/button, bypassing resting navigation.
// Both declarations are needed; no current-state CSS rule is involved.
// The last three rows change only the panel snapshot the second route's trigger
// carries, and compile through the staged path an importer uses.
$snapshotEdits = array(
    'scroll evidence on one route' => static fn(string $html): string => str_replace('class="navbar-end"', 'class="navbar-end" data-blocks-engine-capture-initial-scroll-class="&quot;navbar-end&quot;"', $html),
    'submenu expanded on one route' => static fn(string $html): string => str_replace('class="navbar-item"', 'class="navbar-item unfolded" aria-expanded="true"', $html),
    'different panel link' => static fn(string $html): string => str_replace('/projects/index.html', '/work/index.html', $html),
);
$compileStaged = static function (array $artifact): array {
    $shared = (new ArtifactCompiler())->prepareShared($artifact);
    $receipts = array();
    foreach ((new ArtifactCompiler())->preparePages($artifact, $shared) as $page) array_push($receipts, ...array_values((new ArtifactCompiler())->compilePreparedPages($shared, array($page))));
    return (new ArtifactCompiler())->compose($shared, $receipts)->toWordPressSitePlanView()['wordpress_site_plan'];
};
foreach (array('active', 'is-current', 'is-selected', 'aria-current', 'active with node ids', 'node ids only', 'control', 'scroll lock verified on one route', ...array_keys($snapshotEdits)) as $case) {
    $files = array();
    foreach (array('index.html', 'about/index.html') as $i => $path) {
        $dom = new DOMDocument();
        $dom->loadHTML((string) file_get_contents(dirname(__DIR__) . '/fixtures/header-panel-state/' . $path));
        $adapt = static function (DOMDocument $document, bool $snapshot = false) use ($case, $i, $snapshotEdits): void {
            foreach ($document->getElementsByTagName('*') as $node) {
                if ($snapshot && 1 === $i && str_contains($case, 'node ids')) {
                    $node->setAttribute('data-blocks-engine-node-id', 'route-' . $i . '-' . $node->getNodePath());
                    $node->setAttribute('style', '');
                }
                if (!in_array('active', preg_split('/\s+/', $node->getAttribute('class')) ?: array(), true)) continue;
                if ('active' === $case || 'active with node ids' === $case || isset($snapshotEdits[$case])) continue;
                $replacement = in_array($case, array('is-current', 'is-selected'), true) ? ' ' . $case : '';
                $node->setAttribute('class', str_replace(' active', $replacement, $node->getAttribute('class')));
                if ('aria-current' === $case) $node->setAttribute('aria-current', 'page');
            }
        };
        $adapt($dom);
        foreach ($dom->getElementsByTagName('*') as $node) {
            $attribute = 'data-blocks-engine-capture-dialog-panel-state';
            if (!$node->hasAttribute($attribute)) continue;
            $state = json_decode($node->getAttribute($attribute), true);
            $panel = new DOMDocument();
            $panel->loadHTML('<html><body><div id="snapshot-root">' . $state['html'] . '</div></body></html>');
            $adapt($panel, true);
            $state['html'] = '';
            foreach ($panel->getElementById('snapshot-root')->childNodes as $child) $state['html'] .= $panel->saveHTML($child);
            if (1 === $i && isset($snapshotEdits[$case])) {
                $edited = $snapshotEdits[$case]($state['html']);
                $assert($edited !== $state['html'], $case . ': the snapshot differs');
                $state['html'] = $edited;
            }
            $node->setAttribute($attribute, (string) json_encode($state));
            // Both captures opened the menu, which locks scrolling on the body
            // and marks the trigger. Only the front page's could verify that
            // closing it undid both.
            if ('scroll lock verified on one route' === $case) {
                if (0 === $i) {
                    $node->setAttribute('data-blocks-engine-capture-dialog-ancestor-state', '[{"selector":"body","tag":"body","depth":3,"closed":{"class":""},"opened":{"class":"scroll-locked"}}]');
                    $node->setAttribute('data-blocks-engine-capture-dialog-trigger-state', '[{"selector":"","tag":"a","closed":{"class":""},"opened":{"class":"is-open"},"classTokensOnly":true}]');
                } else $node->setAttribute('data-blocks-engine-capture-dialog-ancestor-unverified', 'ancestor-restoration-unverified');
            }
        }
        $files[] = array('path' => 'website/' . $path, 'content' => $dom->saveHTML());
    }
    $artifact = array('entrypoint' => 'website/index.html', 'provenance' => array('source_url' => 'https://example.test/'), 'files' => $files);
    $plan = isset($snapshotEdits[$case]) || 'scroll lock verified on one route' === $case ? $compileStaged($artifact) : (new ArtifactCompiler())->compile($artifact)->toWordPressSitePlanView()['wordpress_site_plan'];
    $headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['area']));
    if ('different panel link' === $case) {
        $assert(1 !== count($headers), $case . ': a panel that links elsewhere is another header');
        echo $case . ": separate headers\n";
        continue;
    }
    $assert(1 === count($headers) && 'header' === $headers[0]['slug'], $case . ': one shared header part');
    foreach ($plan['pages'] as $page) {
        $assert(!str_contains($page['canonical_block_markup'], 'navbar') && !str_contains($page['canonical_block_markup'], 'wp:navigation'), $case . ': page content does not carry navigation');
    }
    foreach ($plan['templates'] as $template) {
        $assert(str_contains($template['canonical_block_markup'], '"slug":"header"'), $case . ': templates reference the shared header');
    }
    if (!in_array($case, array('control', 'node ids only', 'scroll lock verified on one route'), true)) {
        foreach ($plan['menus'] as $menu) {
            preg_match_all('/<!-- wp:navigation-link (\{.*?\}) \/-->/s', $menu['block_markup'], $links);
            foreach ($links[1] as $json) {
                $link = json_decode($json, true);
                $source = match ($link['label']) { 'Home' => 'website/index.html', 'About' => 'website/about/index.html', default => null };
                if (null === $source) continue;
                $assert(array($source) === ($link['metadata']['blocksEngineCurrentSources'] ?? null), $case . ': current item remains route-specific for ' . $link['label']);
                $assert(!str_contains($link['className'] ?? '', 'active') && !str_contains($link['className'] ?? '', 'current'), $case . ': no frozen current class on shared links');
            }
        }
        $assert(2 <= count($plan['menus']), $case . ': desktop and mobile menus retain current-route metadata');
    }
    echo $case . ": shared header\n";
}
