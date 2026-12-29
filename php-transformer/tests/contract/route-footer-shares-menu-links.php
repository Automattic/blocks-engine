<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };

// The home page has its own footer design. All it shares with the legal pages'
// footer is two links, plain here and menu items there. It still is the home
// page's footer: a part its template binds, not blocks written into the template.
$document = static fn(string $title, string $body): string => '<!doctype html><html lang="en"><head><title>' . $title . '</title><link rel="stylesheet" href="/site.css"></head><body>' . $body . '</body></html>';
$legal = static fn(string $title): string => $document($title, '<div class="legal-shell"><header class="legal-header"><a href="/">Back to site</a></header><main><h1>' . $title . '</h1><p>Text.</p></main><footer class="legal-footer"><strong>Example Co</strong><nav aria-label="Legal"><a href="/privacy/">Privacy</a><a href="/cookies/">Cookies</a></nav></footer></div>');
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(
    'website/site.css' => '.legal-shell{max-width:960px}.legal-footer{border-top:1px solid #ccc}.footer{background:#0b1b33;color:#fff}',
    'website/index.html' => $document('Home', '<div class="site-shell"><header class="header"><strong>Studio</strong></header><main><h1>Numbers</h1></main><footer class="footer"><p>Tagline.</p><div class="footer-nav"><small>Legal</small><a href="/privacy/">Privacy</a><a href="/cookies/">Cookies</a></div></footer></div>'),
    'website/privacy/index.html' => $legal('Privacy policy'),
    'website/cookies/index.html' => $legal('Cookie policy'),
)))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);

$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$footer = static function (string $slug) use ($templates, $plan): string {
    $found = preg_match('/<!--\s*wp:template-part\s+\{"slug":"([^"]+)","area":"footer"/', $templates[$slug] ?? '', $bound);
    return $found ? (string) (array_column($plan['template_parts'], 'canonical_block_markup', 'slug')[$bound[1]] ?? '') : '';
};
$assert(str_contains($footer('front-page'), 'Tagline.') && !str_contains($templates['front-page'], 'Tagline.'), 'The home template binds its own footer part: ' . $templates['front-page']);
$assert(str_contains($footer('page'), 'Example Co'), 'Other pages keep the legal footer: ' . $templates['page']);

echo "route-footer-shares-menu-links: ok\n";
