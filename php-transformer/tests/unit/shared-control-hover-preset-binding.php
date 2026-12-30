<?php
declare(strict_types=1);

/**
 * A hover rule several native buttons share is projected onto their links
 * with the controls as alternatives of the link's parent
 * (`:is(.control-a,.control-b) > link:hover`). It restyles only those
 * controls' links. Read as a hover rule for every button link, it refused
 * the colour presets of every other button on the site, so their colours
 * stayed in author CSS that Global Styles cannot reach.
 *
 * A nested hover inside a media query (Tailwind v4's
 * `&:hover{@media (hover:hover){…}}`) is a state rule too: a preset class
 * must not mask that button's hover background.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$html = <<<'HTML'
<!doctype html><html><head><style>
body{color:#334155;background:#fff;font-family:Arial,sans-serif}
.ink{color:#0f172b}
.side .nav-btn{border:0;background:transparent;color:#475569;font-weight:700}
.side .nav-btn:hover{background:#eef2ff;color:#4338ca}
.btn{padding:8px 16px;border-radius:12px;font-weight:700;border:0}
.bg-deep{background-color:#065f46}
.hover\:bg-mid{&:hover{@media (hover:hover){background-color:#047857}}}
.text-white{color:#fff}
</style></head><body><main>
<aside class="side"><button type="button" class="nav-btn">Dashboard</button><button type="button" class="nav-btn">Teachers</button></aside>
<h2 class="ink">Title</h2><p class="ink">Body copy that is long enough.</p>
<button type="button" class="btn bg-deep hover:bg-mid text-white">Sign up</button>
</main></body></html>
HTML;

$result = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
$plan = (new WordPressSitePlan())->fromCompilerResult($result);
$markup = implode("\n", array_column(array_merge($plan['pages'], $plan['template_parts']), 'canonical_block_markup'));

if (1 !== preg_match('/<!-- wp:button (\{(?:(?!-->).)*\}) -->(?:(?!<!-- wp:button ).)*>Sign up</s', $markup, $match)) {
    throw new RuntimeException("The call-to-action button is missing:\n" . $markup);
}
$attributes = json_decode($match[1], true);
if ('base' !== ($attributes['textColor'] ?? null)) {
    throw new RuntimeException("Another control's hover rule must not keep this button's text colour from its palette preset:\n" . $match[1]);
}
if (isset($attributes['backgroundColor'])) {
    throw new RuntimeException("A preset class would mask the button's nested hover background:\n" . $match[1]);
}

echo "Shared control hover preset binding passed\n";
