<?php
declare(strict_types=1);

/**
 * A server issues an anti-forgery token for one page view. The captured value
 * is spent, so the block for that hidden input keeps the field and drops the
 * value, both as authored and as restated in the captured control state. A
 * hidden value that describes the form is kept.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;

$token = 'Zk3vQ9tL2mX7cB5nR8wY1sD4fG6hJ0pA-Ue_Ki9Oq2T1';
$input = static fn (string $type, string $name, string $value): string => '<input type="' . $type . '" name="' . $name . '" value="' . $value . '" ' . CaptureEvidence::NATIVE_CONTROL_STATE . '="'
    . htmlspecialchars((string) json_encode(array('version' => 1, 'kind' => 'input', 'rendered' => 'hidden' !== $type, 'type' => $type, 'value' => $value, 'defaultValue' => $value, 'checked' => false, 'defaultChecked' => false, 'indeterminate' => false)), ENT_QUOTES) . '">';
$html = '<!doctype html><html lang="en"><head><title>Home</title><link rel="stylesheet" href="/site.css"></head><body><main><h1>Home</h1></main><footer><p>Example Co.</p><form action="/subscribe" method="post"><div class="row"><div class="group">'
    . $input('hidden', '__RequestVerificationToken', $token) . $input('hidden', 'view', 'newsletter-signup') . $input('text', 'email', '')
    . '<button type="submit">Subscribe</button></div></div></form></footer></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('site.css' => 'footer{padding:20px;background:#333;color:#fff}input{padding:8px;border:1px solid #999}', 'index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
$markup = implode('', array_merge(array_column($plan['pages'], 'canonical_block_markup'), array_column($plan['template_parts'], 'canonical_block_markup')));

$failures = array();
if (!str_contains($markup, '/authored-input ')) $failures[] = 'Fixture: the hidden inputs must become input blocks.';
if (str_contains($markup, $token)) $failures[] = 'the spent token value must not be published.';
foreach (array('__RequestVerificationToken', 'newsletter-signup', 'Subscribe') as $kept) if (!str_contains($markup, $kept)) $failures[] = "the form must keep {$kept}.";
if (array() !== $failures) {
    fwrite(STDERR, "Spent request token value contract failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "Spent request token value contract passed.\n";
