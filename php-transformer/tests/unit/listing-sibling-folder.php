<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// A complete, newest-first listing can live outside the posts' folder even
// when there isn't a second page to link to.
$card = static fn(int $n): string => '<article><h2><a href="/notes/entry-' . $n . '/">Baking Note ' . $n . '</a></h2><p>A short summary.</p></article>';
foreach (array('complete' => array(3, 2, 1), 'mixed layouts' => array(3, 2, 1), 'partial' => array(3, 2), 'curated' => array(2, 3, 1), 'lead card' => array(2, 1), 'older lead' => array(3, 2), 'same minute' => array(3, 2, 1), 'monthly folders' => array(3, 2, 1), 'device copies' => array(2, 1)) as $name => $listed) {
    $cards = implode('', array_map($card, $listed));
    if ('mixed layouts' === $name) {
        $cards = str_replace($card(2), '<article><h2><a href="/notes/entry-2/">Baking Note 2</a></h2><ul><li>Keep the card checklist.</li></ul></article>', $cards);
    }
    $lead = array('lead card' => $card(3), 'device copies' => $card(3), 'older lead' => $card(1))[$name] ?? '';
    $body = '<main><h1>Kitchen Journal</h1>' . ('' === $lead ? '' : '<div>' . $lead . '</div>') . '<section>' . $cards . '</section></main>';
    if ('device copies' === $name) {
        $body = '<style>@media (max-width:600px){.data-blocks-engine-capture-desktop-document{display:none}}@media (min-width:601px){.data-blocks-engine-capture-mobile-document{display:none}}</style>'
            . '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-document-scope="">' . $body . '</div><div class="data-blocks-engine-capture-mobile-document" data-blocks-engine-capture-document-scope="">' . $body . '</div>';
    }
    $files = array(
        'index.html' => '<main><h1>Home</h1><p>Welcome to the bakery.</p></main>',
        'journal/index.html' => $body,
    );
    for ($n = 1; $n <= 3; ++$n) {
        $files['notes/entry-' . $n . '/index.html'] = '<html><head><meta property="og:type" content="article"><meta property="article:published_time" content="2026-01-0' . ('same minute' === $name ? min($n, 2) : $n) . 'T00:00:00Z"></head><body><main><h1>Baking Note ' . $n . '</h1><p>Independent article content ' . $n . '.</p></main></body></html>';
    }
    if ('monthly folders' === $name) $files = array_combine(preg_replace('~notes/entry-(\d)~', '2026/0$1/entry-$1', array_keys($files)), preg_replace('~notes/entry-(\d)~', '2026/0$1/entry-$1', $files));
    $plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray());
    $markup = array_column($plan['pages'], null, 'source_path')['journal/index.html']['canonical_block_markup'];
    $live = in_array($name, array('complete', 'mixed layouts', 'lead card', 'same minute', 'monthly folders', 'device copies'), true);
    if ($live !== str_contains($markup, '<!-- wp:query ')) throw new RuntimeException($name . ': unexpected listing projection');
    if ($live && (!str_contains($markup, '"order":"desc"') || ('device copies' === $name ? 2 : 1) !== substr_count($markup, '<!-- wp:post-title'))) throw new RuntimeException($name . ': expected one live, newest-first post template per device');
    if (in_array($name, array('mixed layouts', 'lead card', 'device copies'), true) !== str_contains($markup, '"blocksEngineUncapturedOnly":true')) throw new RuntimeException($name . ': unexpected fallback');
    if ('mixed layouts' === $name) {
        foreach ($listed as $n) if (!str_contains($markup, '/notes/entry-' . $n)) throw new RuntimeException('Captured card was removed');
        if (!str_contains($markup, 'Keep the card checklist.')) throw new RuntimeException('The mixed card content was removed');
        $hooks = array_column($plan['theme']['bootstrap_units'], 'hook');
        foreach (array('query_loop_block_query_vars', 'rest_post_query') as $hook) {
            if (!in_array($hook, $hooks, true)) throw new RuntimeException('Missing uncaptured query hook: ' . $hook);
        }
    }
}
fwrite(STDOUT, "listing-sibling-folder: passed\n");
