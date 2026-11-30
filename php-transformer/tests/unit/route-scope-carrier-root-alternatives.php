<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A route-scoped arm projected onto a native button carrier leads with the
// carrier's role and subject classes (`:where(.blocks-engine-role-control.
// blocks-engine-subject.blocks-engine-subject-class-…)`). Those classes sit
// only on block carriers, never on a document root, so forking the arm into a
// root alternative (`…:where(:root:is(.be-r-…))>…`) ships a selector that
// matches nothing on every route that loads it.
$failures = 0;
$assert = static function (bool $ok, string $message) use (&$failures): void {
    if (!$ok) { ++$failures; fwrite(STDERR, "FAIL: {$message}\n"); }
};
$files = array(array('path' => 'site.css', 'kind' => 'css', 'content' => '.btn{display:inline-flex;padding:4px 12px;background:#123;color:#fff}.btn:hover{background:#456}.card{margin:3px}'));
$files[] = array('path' => 'index.html', 'kind' => 'html', 'content' => '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><main><div class="card"><h2>A</h2><p>Text</p></div></main></body></html>');
$files[] = array('path' => 'other.html', 'kind' => 'html', 'content' => '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><main><div class="card"><p>B</p><a class="btn" href="/index.html">Book now</a></div></main></body></html>');
$result = (new ArtifactCompiler())->compile(array('files' => $files))->toArray();
$css = (string) (array_column($result['assets'], 'content', 'path')['site.css'] ?? '');

$assert(1 === preg_match('/:where\(:root:is\(\.be-r-[0-9a-f]+\)\) :where\(\.blocks-engine-role-control\.blocks-engine-subject\.blocks-engine-subject-class-[0-9a-f]+\)[^{,]*:hover/', $css), 'fixture scopes the carrier hover arm to the route that renders the button: ' . $css);
$assert(0 === preg_match('/\.blocks-engine-subject-class-[0-9a-f]+\)[^{, ]*:where\(:root/', $css), 'a carrier-only compound gets no root alternative: ' . $css);

if ($failures) exit(1);
echo "Route scoping forks no root alternative for carrier-only compounds\n";
