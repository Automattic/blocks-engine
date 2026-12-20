<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// One header on every route. Its account wrapper fades in when it enters the
// viewport, and the link inside it fades in after it; the link stays hidden
// until the wrapper gains `loaded`. Each route's capture settled that race on
// its own: on some routes both entrances were observed and the wrapper never
// gained `loaded`; on others the wrapper was already `loaded` when the
// observer attached, so the link's entrance was not observed at all. Chrome
// identity ignores the difference, so every route shares one header part.
// The part must keep one route's copy whole, and prefer a route that observed
// both entrances: combining the `loaded` wrapper of one route with the link
// entrance of another leaves the link opaque before its entrance replays.
// The same holds when the header also carries a form whose runtime binding
// moves into the part with it: the binding still resolves inside the part.
$compile = static function (bool $form) use ($assert): void {
    $files = array('style.css' => 'header{line-height:1}.fade{opacity:0;transition:opacity .9s}.fade.fade-in{opacity:1}.account .account-link{opacity:0}.account.loaded .account-link{opacity:1}');
    $entrance = static fn(string $before): string => htmlspecialchars((string) json_encode(array('attributes' => array('class' => array('before' => $before, 'after' => $before . ' fade-in')), 'rootMargin' => '0px', 'threshold' => array(0), 'repeat' => false)), ENT_QUOTES);
    // Whether the wrapper was already `loaded`, and which entrances the capture observed.
    $routes = array(
        // The entry route (and the first one listed): the wrapper loaded first.
        'index.html' => array('loaded' => true, 'wrapper' => true, 'link' => false),
        'about/index.html' => array('loaded' => false, 'wrapper' => true, 'link' => true),
        'contact/index.html' => array('loaded' => false, 'wrapper' => true, 'link' => true),
        'visit/index.html' => array('loaded' => true, 'wrapper' => true, 'link' => false),
        'news/index.html' => array('loaded' => true, 'wrapper' => false, 'link' => false),
    );
    foreach ($routes as $source => $state) {
        $wrapper = 'account fade' . ($state['loaded'] ? ' loaded' : '');
        $files[$source] = '<!doctype html><html><head><title>' . $source . '</title><link rel="stylesheet" href="/style.css"></head><body>'
            . '<header><nav><a href="/about/">About</a> <a href="/contact/">Contact</a> <a href="/visit/">Visit</a> <a href="/news/">News</a></nav>'
            . ($form ? '<form><label>Email<input type="email" name="email"></label><button type="submit">Join</button></form>' : '')
            . '<div class="' . $wrapper . ' fade-in"' . ($state['wrapper'] ? ' ' . CaptureEvidence::VIEWPORT_ENTRANCE . '="' . $entrance($wrapper) . '"' : '') . ' ' . CaptureEvidence::RUNTIME_STATE_CLASSES . '="fade' . ($state['loaded'] ? ' loaded' : '') . ' fade-in">'
            . '<a href="/account/" class="account-link fade fade-in"' . ($state['link'] ? ' ' . CaptureEvidence::VIEWPORT_ENTRANCE . '="' . $entrance('account-link fade') . '"' : '') . ' ' . CaptureEvidence::RUNTIME_STATE_CLASSES . '="fade fade-in">Account</a></div></header>'
            . '<main><h1>Page ' . $source . '</h1><p>Body of ' . $source . '</p></main>'
            . '<footer><p>Footer</p></footer></body></html>';
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);

    $headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
    $assert(1 === count($headers), 'Every route shares one header part, got: ' . implode(', ', array_column($headers, 'slug')));
    $markup = $headers[0]['canonical_block_markup'];
    $name = preg_quote(CaptureEvidence::VIEWPORT_ENTRANCE, '/');
    $wrapper = null;
    if (preg_match_all('/<!-- wp:group (\{.*?\}) -->/', $markup, $groups)) foreach ($groups[1] as $json) {
        $attrs = json_decode($json, true);
        if (is_array($attrs) && str_starts_with((string) ($attrs['className'] ?? ''), 'account ')) $wrapper = $attrs;
    }
    $assert('account fade fade-in' === ($wrapper['className'] ?? null), 'The shared header keeps a wrapper that never loaded: ' . $markup);
    $wrapperEntrance = json_decode((string) ($wrapper['metadata']['blocksEngineRuntimeAttributes'][CaptureEvidence::VIEWPORT_ENTRANCE] ?? ''), true);
    $assert('account fade' === ($wrapperEntrance['attributes']['class']['before'] ?? null), 'The wrapper keeps its observed entrance, starting from the same route\'s unloaded wrapper: ' . $markup);
    $assert(1 === preg_match('/<a\b[^>]*class="account-link[^>]*\s' . $name . '=/', $markup), 'The shared header keeps the link entrance that same route observed: ' . $markup);
    $assert(!str_contains($markup, 'loaded'), 'No other route\'s loaded wrapper state leaks into the shared copy: ' . $markup);
    foreach ($plan['pages'] as $page) {
        $assert(!str_contains($page['canonical_block_markup'], '<header'), $page['source_path'] . ' keeps no header in post content.');
    }
    if ($form) {
        $bindings = array();
        foreach ($plan['runtime_declarations'] as $declaration) foreach ($declaration['payload']['entities'] ?? array() as $entity) foreach ($entity['bindings'] ?? array() as $binding) if ($headers[0]['source_path'] === ($binding['source_path'] ?? null)) $bindings[] = $binding;
        $assert(1 === count($bindings), 'The header form keeps one runtime binding in the shared part.');
        $assert($bindings[0]['search_block_markup'] === substr($markup, $bindings[0]['position']['offset'], $bindings[0]['position']['length']), 'The form binding resolves inside the shared part.');
    }
};
$compile(false);
$compile(true);

echo "shared-header-entrance-member-evidence contract passed\n";
