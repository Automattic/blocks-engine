<?php
declare(strict_types=1);

/**
 * What a site's selector evidence says is read once, when the shared plan is
 * prepared. Page workers take it from the plan and judge every selector and
 * custom property as if they had read the evidence themselves.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\PreparedPageAnalysis;
use Automattic\BlocksEngine\PhpTransformer\Css\UnreachableSelectorPruner;

$check = static function (bool $ok, string $message): void {
    if (!$ok) { fwrite(STDERR, "site-selector-facts-once: {$message}\n"); exit(1); }
};

$css = ':root{--brand-ink:#123;--brand-unused:#456;--7:1}.card{color:var(--brand-ink)}.absent{color:red}.h2{margin:0}.is-open{top:0}'
    . '.js-state-on{left:0}[data-seen]{right:0}[data-never]{right:1px}aside{bottom:0}.card:is(.absent,.x404){top:1px}#top{top:2px}';
$pages = array(
    '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><h2 id="top" class="card 404 x404" data-seen="1">A</h2><script>el.className="js-state-"+state</script></body></html>',
    '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><p class="card">B</p><form><input type="password"></form></body></html>',
);
$artifact = array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => $pages[0]),
    array('path' => 'login.html', 'content' => $pages[1]),
    array('path' => 'site.css', 'content' => $css),
));
$shared = (new ArtifactCompiler())->prepareShared($artifact);
$facts = $shared['analysis']['site_selector_facts'] ?? null;
$check(is_array($facts), 'the shared plan must carry the facts');
$check($facts === json_decode((string) json_encode($facts, JSON_THROW_ON_ERROR), true), 'the facts must survive a plan stored as JSON');

// The same questions, answered from the evidence and from the facts.
$evidence = $shared['analysis']['site_selector_evidence'];
if ('' !== ($shared['analysis']['sidecar_selector_evidence'] ?? '')) $evidence[] = $shared['analysis']['sidecar_selector_evidence'];
$files = $shared['artifact']['files'];
$read = (new PreparedPageAnalysis($files))->selectorPruner($evidence, array());
$told = (new PreparedPageAnalysis($files))->selectorPruner($evidence, array(), $facts);
foreach (array('.card', '.absent', '.x404', '.h2', '#top', '.is-open', '.wp-block-group', '.js-state-on', '.js-other', '[data-seen]', '[data-never]', 'aside', 'h2', 'h3', '.card:is(.absent,.card)', '.card:is(.absent)', '.card:not(.absent)') as $selector) {
    $check($read->reachable($selector) === $told->reachable($selector), "{$selector} must be judged alike");
    $check($read->reachable($selector, true) === $told->reachable($selector, true), "{$selector} must be judged alike with ids kept");
}
$check($read->prune($css) === $told->prune($css), 'a stylesheet must be pruned alike');
$check(!str_contains($told->prune($css), '--brand-unused') && str_contains($told->prune($css), '--brand-ink:#123'), 'the facts must name the properties that are read');
$check($read->hasPasswordField && $told->hasPasswordField, 'the facts must name a password field');
$page = array(array('path' => 'login.html', 'kind' => 'html', 'content' => '<html><head><style>.card{color:var(--brand-unused)}</style></head></html>'));
$check((new PreparedPageAnalysis($files))->selectorPruner($evidence, $page, $facts)->prune($css) === (new PreparedPageAnalysis($files))->selectorPruner($evidence, $page)->prune($css), "a page's own readers must be added alike");

// A fragment proves no absence of element types, with or without facts.
$fragment = array('<p class="card">A</p>');
$check((new UnreachableSelectorPruner($fragment, true, null, (new UnreachableSelectorPruner($fragment, true))->facts()))->reachable('aside'), 'a fragment must keep its element types');

// A worker told the facts does not read them again: answers come from the plan.
$changed = array('names' => str_replace('card', 'other', $facts['names'])) + $facts;
$check(!(new PreparedPageAnalysis($files))->selectorPruner($evidence, array(), $changed)->reachable('.card'), 'a worker must take the answer from the plan');

echo "site-selector-facts-once: ok\n";
