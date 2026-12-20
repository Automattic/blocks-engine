<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// One header on every route. Its account link fades in when it enters the
// viewport. Most routes' captures record that entrance; on others the link
// was already visible when the entrance observer attached, so the capture
// keeps only the settled runtime-state classes. Chrome identity ignores the
// difference, so every route shares one header part. Whichever route's copy
// the part keeps, it carries the entrance some member route observed: the
// source animates the link on those routes, and the shared header must not
// lose that on them. The same holds when the header also carries a form whose runtime binding
// moves into the part with it: the binding still resolves inside the part.
$compile = static function (bool $form) use ($assert): void {
    $files = array('style.css' => 'header{line-height:1}.fade{opacity:0;transition:opacity .9s}.fade.fade-in{opacity:1}');
    $entrance = htmlspecialchars((string) json_encode(array('attributes' => array('class' => array('before' => 'account-link fade', 'after' => 'account-link fade fade-in')), 'rootMargin' => '0px', 'threshold' => array(0), 'repeat' => false)), ENT_QUOTES);
    $routes = array(
        // The entry route (and the first one listed) settled before capture.
        'index.html' => false,
        'about/index.html' => true,
        'contact/index.html' => true,
        'visit/index.html' => true,
        'news/index.html' => false,
    );
    foreach ($routes as $source => $entered) {
        $files[$source] = '<!doctype html><html><head><title>' . $source . '</title><link rel="stylesheet" href="/style.css"></head><body>'
            . '<header><nav><a href="/about/">About</a> <a href="/contact/">Contact</a> <a href="/visit/">Visit</a> <a href="/news/">News</a></nav>'
            . ($form ? '<form><label>Email<input type="email" name="email"></label><button type="submit">Join</button></form>' : '')
            . '<a href="/account/" class="account-link fade fade-in"' . ($entered ? ' ' . CaptureEvidence::VIEWPORT_ENTRANCE . '="' . $entrance . '"' : '') . ' ' . CaptureEvidence::RUNTIME_STATE_CLASSES . '="fade fade-in">Account</a></header>'
            . '<main><h1>Page ' . $source . '</h1><p>Body of ' . $source . '</p></main>'
            . '<footer><p>Footer</p></footer></body></html>';
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);

    $headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
    $assert(1 === count($headers), 'Every route shares one header part, got: ' . implode(', ', array_column($headers, 'slug')));
    $assert(1 === preg_match('/<a\b[^>]*class="account-link[^>]*\s' . preg_quote(CaptureEvidence::VIEWPORT_ENTRANCE, '/') . '=/', $headers[0]['canonical_block_markup']), 'The shared header keeps the account link entrance its member routes observed: ' . $headers[0]['canonical_block_markup']);
    foreach ($plan['pages'] as $page) {
        $assert(!str_contains($page['canonical_block_markup'], '<header'), $page['source_path'] . ' keeps no header in post content.');
    }
    if ($form) {
        $bindings = array();
        foreach ($plan['runtime_declarations'] as $declaration) foreach ($declaration['payload']['entities'] ?? array() as $entity) foreach ($entity['bindings'] ?? array() as $binding) if ($headers[0]['source_path'] === ($binding['source_path'] ?? null)) $bindings[] = $binding;
        $assert(1 === count($bindings), 'The header form keeps one runtime binding in the shared part.');
        $assert($bindings[0]['search_block_markup'] === substr($headers[0]['canonical_block_markup'], $bindings[0]['position']['offset'], $bindings[0]['position']['length']), 'The form binding resolves inside the shared part.');
    }
};
$compile(false);
$compile(true);

echo "shared-header-entrance-member-evidence contract passed\n";
