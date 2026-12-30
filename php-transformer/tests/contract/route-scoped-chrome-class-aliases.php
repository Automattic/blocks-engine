<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };

// Builders name chrome classes per route and scope each rule under the
// route's own page class (`.page-a .bar-1` on one route, `.page-b .bar-2` on
// another). Equal rules are one header design, shared as one part. With a
// rule that differs, the two banners tie 1:1 as body-level ones do (#8746):
// the entry header is the site header and About renders its own variant.
$page = static fn (string $scope, string $bar, string $rule, string $title): string => '<!doctype html><html><head><meta charset="utf-8"><title>' . $title . '</title>'
    . '<style>.' . $scope . ' .' . $bar . '{' . $rule . '}</style></head><body><div class="' . $scope . '">'
    . '<header class="' . $bar . '"><a href="/">Acme</a><nav><a href="/">Home</a><a href="/about/">About</a></nav></header>'
    . '<main><h1>' . $title . '</h1><p>' . $title . ' body text.</p></main></div></body></html>';
$rule = 'display:flex;padding:16px;background:#222;color:#fff';
foreach (array('equal rules' => array($rule, 1), 'differing rules' => array('display:flex;padding:8px;background:#222;color:#fff', 2)) as $label => [$other, $parts]) {
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => $page('page-a', 'bar-1', $rule, 'Home'),
        'about/index.html' => $page('page-b', 'bar-2', $other, 'About'),
    )))->toArray()['source_reports']['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    $headers = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === ($part['area'] ?? null)));
    $assert($parts === count($headers), "{$label}: {$parts} header part(s): " . json_encode(array_column($plan['diagnostics'], 'code')));
    $sources = array_map(static fn (array $part): array => array_keys($part['provenance']['sources'] ?? array()), array_column($headers, null, 'slug'));
    $assert((1 === $parts ? array('about/index.html', 'index.html') : array('index.html')) === ($sources['header'] ?? null) && (1 === $parts || array(array('about/index.html')) === array_values(array_diff_key($sources, array('header' => true)))), "{$label}: the entry header is the site header" . (1 === $parts ? '.' : ' and About has its own variant.'));
    foreach ($plan['pages'] as $row) {
        $assert(!str_contains((string) $row['canonical_block_markup'], 'Acme'), "{$label}: {$row['source_path']} keeps no header in content.");
    }
}

echo "route-scoped-chrome-class-aliases contract passed\n";
