<?php
declare(strict_types=1);

/**
 * A one-page app holds its site view (header, sections, footer) beside a
 * hidden app view a script swaps in, closed dialogs and fixed widgets. The
 * site view is the frame of every template, so a page, post or 404 renders
 * the shared header and footer. The app view stays page content (it can hold
 * its own main landmark or a form).
 *
 * The front page renders that frame too when its blocks beside the view are
 * out of flow by the page's own styles: hidden, or fixed to the viewport with
 * nothing in the view containing, inheriting into or painting over them. They
 * then render the same from inside the view's content gap. A block in flow,
 * or a fixed one the view would contain, keeps the front page's chrome in its
 * content.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$site = '<div class="site-view"><header class="masthead"><p>Acme School</p><button>Log in</button></header>'
    . '<section><h1>Welcome</h1><p>Intro copy</p></section><section><h2>News</h2><p>News copy</p></section>'
    . '<footer class="site-foot"><p>Foot copy</p></footer></div>';
$app = static fn(string $panel, string $class = 'app-view is-hidden'): string => '<div class="' . $class . '"><header class="app-bar"><h2>Dashboard</h2><button>Log out</button></header>' . $panel . '</div>';
$main = '<main class="panel"><h2>Panel</h2><p>Panel copy</p></main>';
$form = '<div class="panel"><h2>Panel</h2><form class="note-form"><label>Note <input name="note"></label><button type="submit">Save</button></form></div>';
$dialog = '<div class="sheet is-hidden"><h2>Sign in</h2><form><label>Email <input name="email"></label><button type="submit">Go</button></form></div>';
$chat = '<a class="chat" href="#help">Help</a>';
$fixed = '.sheet{position:fixed;inset:0;z-index:50}.chat{position:fixed;bottom:16px;right:16px;z-index:40}';
// name => [styles, body after the site view, body before it, front page framed]
$cases = array(
    'hidden app view with its own main' => array('.is-hidden{display:none}', $app($main), '', true),
    'hidden app view with a form' => array('.is-hidden{display:none}', $app($form), '', true),
    'closed dialog before the view, floating link after it' => array('.is-hidden{display:none}' . $fixed, $app($form) . $chat, $dialog, true),
    'app view in flow' => array('', $app($main, 'app-view'), '', false),
    'app view shown on wide screens' => array('.is-hidden{display:none}@media (min-width:900px){.app-view{display:block}}', $app($main), '', false),
    'floating link without an inset' => array('.is-hidden{display:none}.chat{position:fixed;z-index:40}', $app($form) . $chat, '', false),
    'floating link level with the footer' => array('.is-hidden{display:none}' . $fixed . '.site-foot{position:relative;z-index:40}', $app($form) . $chat, '', false),
    'site view that contains fixed blocks' => array('.is-hidden{display:none}' . $fixed . '.site-view{transform:translateZ(0)}', $app($form) . $chat, '', false),
    'next-sibling rule on the view' => array('.is-hidden{display:none}.site-view+.app-view{color:red}', $app($main), '', false),
);
foreach ($cases as $name => [$styles, $after, $before, $framed]) {
    $html = '<!doctype html><html><head><style>' . $styles . '</style></head><body>' . $before . $site . $after . '</body></html>';
    $plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray());
    $slugs = array();
    foreach ($plan['template_parts'] as $part) if (in_array($part['area'] ?? '', array('header', 'footer'), true)) $slugs[$part['area']] = (string) $part['slug'];
    if (2 !== count($slugs)) throw new RuntimeException($name . ': the site view gives a header and a footer part, got ' . json_encode($slugs));
    $templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
    foreach (array('page', 'single', '404', 'index') as $slug) {
        $markup = (string) ($templates[$slug] ?? '');
        foreach ($slugs as $area => $part) if (!str_contains($markup, '"slug":"' . $part . '"')) throw new RuntimeException($name . ': the ' . $slug . ' template places the ' . $area . ' part: ' . $markup);
        if (str_contains($markup, 'Dashboard') || str_contains($markup, 'Help')) throw new RuntimeException($name . ': the blocks beside the view stay out of the ' . $slug . ' template: ' . $markup);
    }
    if (!str_contains((string) $templates['page'], 'wp:post-content')) throw new RuntimeException($name . ': the page template frames the post content.');
    $frontTemplate = (string) ($templates['front-page'] ?? $templates['page']);
    $front = (string) $plan['pages'][0]['canonical_block_markup'];
    foreach (array('Welcome', 'Dashboard', 'Sign in', 'Help') as $copy) {
        if ($framed && str_contains($html, '>' . $copy . '<') && !str_contains($front, '>' . $copy . '<')) throw new RuntimeException($name . ': the front page content keeps "' . $copy . '".');
    }
    foreach ($slugs as $area => $part) {
        $inTemplate = str_contains($frontTemplate, '"slug":"' . $part . '"');
        $inContent = substr_count($front, '"slug":"' . $part . '"');
        if ($framed && (!$inTemplate || 0 !== $inContent)) throw new RuntimeException($name . ': the front page template frames its content with the ' . $area . ' part: ' . $frontTemplate);
        if (!$framed && ($inTemplate || 1 !== $inContent)) throw new RuntimeException($name . ': the front page renders its ' . $area . ' once, from its content: ' . $frontTemplate);
    }
}

echo "app-view-generic-template-frame: passed\n";
