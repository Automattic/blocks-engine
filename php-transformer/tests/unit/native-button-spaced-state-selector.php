<?php
declare(strict_types=1);

/**
 * A native button's hover rule written with a space before its block
 * (`.toggle:hover {color:…}`) is restated on the button link with an
 * edited-property guard. The guard belongs on the link itself. Appended
 * after the selector's trailing space it became a descendant step, so the
 * restated hover colour targeted the link's children. The site's preset
 * cascade then saw a hover colour rule that could reach any element and
 * refused to bind colour presets anywhere on the page.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$html = <<<'HTML'
<!doctype html><html><head><style>
body{color:#334155;background:#fff;font-family:Arial,sans-serif}
.ink{color:#0f172b}
.toggle { color:#64748b }
.toggle:hover { color:#1e293b }
</style></head><body><main>
<h2 class="ink">Title</h2><p class="ink">Body copy that is long enough.</p><p class="ink">More copy.</p>
<button type="button" class="toggle">Toggle</button>
</main></body></html>
HTML;

$result = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
$plan = (new WordPressSitePlan())->fromCompilerResult($result);
$css = '';
foreach ($plan['writes'] as $write) {
    if (str_ends_with((string) $write['target_path'], '.css')) $css .= (string) ($write['payload']['data'] ?? $write['payload']['content'] ?? '') . "\n";
}
$markup = implode("\n", array_column(array_merge($plan['pages'], $plan['template_parts']), 'canonical_block_markup'));

if (1 !== preg_match('/>:where\(\.wp-block-button__link\):hover:not\(\.has-text-color\)[^{]*\{color:#1e293b\}/', $css)) {
    throw new RuntimeException("The restated hover colour must guard the button link itself, not its descendants:\n" . $css);
}
if (str_contains($css, ':hover:not(be-t-0) :not(') || str_contains($css, ':hover :not(')) {
    throw new RuntimeException("A restated hover arm gained a descendant step:\n" . $css);
}
if (1 !== preg_match('/<!-- wp:paragraph \{[^}]*"textColor":"contrast"/', $markup)) {
    throw new RuntimeException("The paragraph colour must bind to its palette preset:\n" . $markup);
}

echo "Native button spaced state selector passed\n";
