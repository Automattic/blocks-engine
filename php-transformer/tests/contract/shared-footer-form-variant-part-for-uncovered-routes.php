<?php
declare(strict_types=1);

/**
 * Three pages and three posts share a footer that holds a form. The posts
 * also load a stylesheet that restyles every button, so their form entity is
 * not the pages' and cannot move into the pages' footer part. The posts'
 * footers are equivalent to each other, so they share a second footer part,
 * with its own form binding, bound by the template posts use: `single`. A post
 * authored later then renders the same template, shell and layout as the
 * imported posts. No post keeps its footer inline and no post needs an
 * override template to leave the pages' part out.
 *
 * Checked with one document per route and with a desktop and a mobile device
 * document per route, whose footers each hold a copy of the form.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$failures = array();
foreach (array('single document' => array(''), 'device documents' => array('desktop', 'mobile')) as $mode => $devices) {
    $document = static function (string $device, string $main) use ($devices): string {
        $chrome = '<header><nav><a href="/">Home</a> <a href="/about/">About</a> <a href="/contact/">Contact</a> <a href="/post/first/">First</a></nav></header>'
            . $main
            . '<footer><p>© 2026 Example Co.</p><form action="/subscribe" method="post"><label for="email' . $device . '">Email</label><input id="email' . $device . '" type="email" name="email"><button type="submit">Subscribe</button></form></footer>';
        return 1 === count($devices) ? $chrome : '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-device-document="' . $device . '" data-blocks-engine-capture-document-scope="">' . $chrome . '</div>';
    };
    $route = static fn (string $title, string $links, string $main): string => '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>' . $title . '</title><link rel="stylesheet" href="/site.css">' . $links . '</head><body>'
        . implode('', array_map(static fn (string $device): string => $document($device, $main), $devices)) . '</body></html>';
    $files = array(
        array('path' => 'site.css', 'content' => 'body{margin:0}header,footer{padding:20px;background:#333;color:#fff}'),
        array('path' => 'blog.css', 'content' => '.post{max-width:740px;margin:0 auto}button{font-family:Georgia,serif}'),
    );
    foreach (array('index.html' => 'Home', 'about/index.html' => 'About', 'contact/index.html' => 'Contact') as $path => $title) {
        $files[] = array('path' => $path, 'content' => $route($title, '', '<main><h1>' . $title . '</h1><p>Body text for ' . $title . '.</p></main>'), 'metadata' => array('post_type' => 'page'));
    }
    foreach (array('first', 'second', 'third') as $slug) {
        $title = 'Post ' . ucfirst($slug);
        $files[] = array('path' => "post/{$slug}/index.html", 'content' => $route($title, '<link rel="stylesheet" href="/blog.css">', '<main><article class="post"><h1>' . $title . '</h1><div class="post-body"><p>Body text for ' . $title . '.</p></div></article></main>'), 'metadata' => array('post_type' => 'post'));
    }
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
    $plan = $result['source_reports']['wordpress_site_plan'] ?? null;
    if (!is_array($plan)) {
        $errors = array_column(array_filter($result['diagnostics'] ?? array(), static fn (array $diagnostic): bool => 'error' === ($diagnostic['severity'] ?? null)), 'message');
        $failures[] = "{$mode}: the site plan must compose: " . json_encode($errors);
        continue;
    }
    WordPressSitePlan::assertValid($plan);

    $parts = array_column($plan['template_parts'], null, 'slug');
    $templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
    // Footer copy may factor into a part both footer parts nest.
    $carriesFooter = static function (string $markup) use (&$carriesFooter, $parts): bool {
        if (str_contains($markup, 'Subscribe')) return true;
        preg_match_all('/<!--\s*wp:template-part\s+\{[^}]*"slug":"([^"]+)"/', $markup, $found);
        foreach ($found[1] as $slug) if (isset($parts[$slug]) && $carriesFooter((string) $parts[$slug]['canonical_block_markup'])) return true;
        return false;
    };
    $footers = array_filter($parts, static fn (array $part): bool => 'footer' === ($part['area'] ?? null) && 'shared_shell' === ($part['placement']['kind'] ?? null) && $carriesFooter((string) $part['canonical_block_markup']));
    if (2 !== count($footers)) $failures[] = "{$mode}: pages and posts must each share one template-bound footer part, got " . json_encode(array_keys($footers)) . '.';
    $footerOf = static function (string $markup) use ($footers): array {
        preg_match_all('/<!--\s*wp:template-part\s+\{[^}]*"slug":"([^"]+)"/', $markup, $found);
        return array_values(array_intersect($found[1], array_keys($footers)));
    };
    $pageFooter = $footerOf((string) ($templates['page'] ?? $templates['index'] ?? ''));
    $singleFooter = $footerOf((string) ($templates['single'] ?? ''));
    if (1 !== count($pageFooter)) $failures[] = "{$mode}: the page template must bind one footer part, got " . json_encode($pageFooter) . '.';
    if (1 !== count($singleFooter)) $failures[] = "{$mode}: the single template must bind one footer part, got " . json_encode($singleFooter) . '.';
    if (array() !== $pageFooter && $pageFooter === $singleFooter) $failures[] = "{$mode}: posts must bind their own footer part, not the pages' part.";
    foreach (array('front-page', 'index', '404') as $slug) if (isset($templates[$slug]) && $footerOf($templates[$slug]) !== $pageFooter) $failures[] = "{$mode}: template {$slug} must bind the pages' footer part.";
    // New posts render `single`: it must carry the imported posts' shell and slot.
    $single = (string) ($templates['single'] ?? '');
    if (!str_contains($single, '"slug":"header"') || !str_contains($single, '<!-- wp:post-content')) $failures[] = "{$mode}: the single template must keep the header and the post content slot.";
    foreach (array_keys($templates) as $slug) if (str_starts_with((string) $slug, 'single-')) $failures[] = "{$mode}: posts must not need override template {$slug}.";
    foreach ($plan['pages'] as $page) {
        $markup = (string) $page['canonical_block_markup'];
        if ($carriesFooter($markup)) $failures[] = "{$mode}: {$page['source_path']} must not keep its footer inline.";
        if ('post' === ($page['post_type'] ?? null) && isset($page['route_template'])) $failures[] = "{$mode}: {$page['source_path']} must render the single template, not {$page['route_template']}.";
        if ('post' === ($page['post_type'] ?? null) && !str_contains($markup, 'Body text for')) $failures[] = "{$mode}: {$page['source_path']} must keep its article.";
    }
    $bindings = array();
    foreach ($plan['runtime_declarations'] as $declaration) {
        if ('forms' !== ($declaration['type'] ?? null)) continue;
        foreach ($declaration['payload']['entities'] ?? array() as $entity) foreach ($entity['bindings'] ?? array() as $binding) $bindings[] = (string) ($binding['source_path'] ?? '');
    }
    sort($bindings);
    $expected = array();
    foreach (array_keys($footers) as $slug) foreach ($devices as $device) $expected[] = "wordpress-site-plan/shared/{$slug}#footer";
    sort($expected);
    if ($expected !== $bindings) $failures[] = "{$mode}: each footer part must anchor its own form binding per device document, got " . json_encode($bindings) . '.';
    foreach ($plan['diagnostics'] ?? array() as $diagnostic) if ('wordpress_site_plan_shell_retained_runtime_binding' === ($diagnostic['code'] ?? null)) $failures[] = "{$mode}: no route may keep its footer for its form binding: " . ($diagnostic['message'] ?? '');
}

if (array() !== $failures) throw new RuntimeException(implode("\n", array_unique($failures)));
echo "shared-footer-form-variant-part-for-uncovered-routes: passed\n";
