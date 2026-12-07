<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A captured app frame carries chrome with content of its own (a scroll
// marker after the app) around every page. Each generated template keeps the
// frame, but the byte-identical marker subtree is stored once in a shared part
// rather than repeated in every template.
$fail = static function (string $message): never { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); };
$page = static fn(string $title): string => '<html><head><title>' . $title . '</title>'
    . '<style>*{box-sizing:border-box}.container{max-width:1280px;margin:0 auto;padding:0 20px}.app{min-height:100vh}#root>.scroll-marker{height:1px;overflow:hidden}</style>'
    . '</head><body><div id="root"><div class="app"><header><strong>Atelier</strong><nav><a href="/">Home</a><a href="/about/">About</a></nav></header>'
    . '<main><section><div class="container"><h1>' . $title . '</h1><p>Read about ' . $title . ' and the work we do at the atelier.</p></div></section></main>'
    . '<footer><p>Atelier contact details</p></footer></div>'
    . '<div id="scroll-bottom" class="scroll-marker"><span class="scroll-marker-label">bottom of page</span></div></div></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('Home'),
    'about/index.html' => $page('About'),
    'contact/index.html' => $page('Contact'),
)))->toWordPressSitePlanView()['wordpress_site_plan'];

$framed = array_filter($plan['templates'], static fn(array $template): bool => !empty($template['shell_frame']));
if (count($framed) < 2) $fail('the captured frame should wrap more than one generated template');
$shared = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => str_contains((string) $part['canonical_block_markup'], 'bottom of page')));
if (1 !== count($shared)) $fail('the repeated frame marker should be stored in exactly one shared part');
$part = $shared[0];
if (!str_starts_with($part['slug'], 'frame-decoration') || empty($part['placement']['unwrap_frontend'])) $fail('the shared frame chrome must render unwrapped on the frontend');
if (str_contains($part['canonical_block_markup'], 'wp:post-content') || str_contains($part['canonical_block_markup'], 'wp:template-part')) $fail('the shared chrome must not hold the content slot or a part reference');
$write = array_column($plan['writes'], 'payload', 'target_path')['parts/' . $part['slug'] . '.html']['data'] ?? null;
if ($part['canonical_block_markup'] !== $write) $fail('the shared frame chrome must be written to the theme');
$owners = $part['placement']['template_slugs'];
if (count($owners) < 2) $fail('the shared frame chrome must be referenced by every template that repeated it');
foreach ($plan['templates'] as $template) {
    $markup = (string) $template['canonical_block_markup'];
    if (str_contains($markup, 'bottom of page')) $fail("{$template['slug']} still repeats the frame marker");
    $references = substr_count($markup, 'wp:template-part {"slug":"' . $part['slug'] . '"');
    if (in_array($template['slug'], $owners, true) ? 1 !== $references : 0 !== $references) $fail("{$template['slug']} must reference the shared chrome exactly where it was");
}
echo "shared-frame-chrome-subtree: passed\n";
