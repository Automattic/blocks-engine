<?php
declare(strict_types=1);

/**
 * A framework numbers a page's forms in render order (`form0`, `form1`), so
 * one footer form has another id on a route with more forms before it. The
 * capture pairs the footer's elements across its device documents by a hash
 * of the nearest id, so those pairing classes, and the subject class that
 * restates one on a converted button, change with the number. It is the same
 * footer, and every route shares one part. A route whose stylesheet names its
 * form id, or whose footer form differs, keeps a footer of its own.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$footer = static function (int $number, string $device, string $action): string {
    $id = 'form' . $number;
    $suffix = 'mobile' === $device ? '--data-blocks-engine-capture-mobile' : '';
    $pair = static fn (string $tag): string => 'data-blocks-engine-capture-responsive-counterpart-' . substr(hash('sha256', "{$id}:{$tag}:1"), 0, 12) . '" data-blocks-engine-capture-responsive-source="' . "{$id}:{$tag}:1";
    return '<footer><p>© 2026 Example Co.</p><div id="signup' . $suffix . '" data-blocks-engine-capture-responsive-fragment="signup"><form id="' . $id . $suffix . '" action="' . $action . '" method="post" data-blocks-engine-capture-responsive-fragment="' . $id . '">'
        . '<h4 class="' . $pair('h4') . '">Sign up</h4><input id="email' . $suffix . '" type="email" name="email" placeholder="Email">'
        . '<button type="submit" class="btn ' . $pair('button') . '">Subscribe</button><p class="small ' . $pair('p') . '">See the <a href="/about/" class="' . $pair('a') . '">terms</a></p></form></div></footer>';
};
$document = static fn (string $device, string $title, int $number, string $action): string => '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-device-document="' . $device . '" data-blocks-engine-capture-document-scope="">'
    . '<header><nav><a href="/">Home</a> <a href="/about/">About</a> <a href="/work/">Work</a> <a href="/contact/">Contact</a></nav></header>'
    . '<main><h1>' . $title . '</h1><p>Body text for ' . $title . '.</p></main>' . $footer($number, $device, $action) . '</div>';
$compile = static function (string $contactHead = '', string $contactAction = '/subscribe') use ($document): array {
    $page = static fn (string $title, int $number, string $head = '', string $action = '/subscribe'): string => '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>' . $title . '</title><link rel="stylesheet" href="/site.css">' . $head . '</head><body>'
        . $document('desktop', $title, $number, $action) . $document('mobile', $title, $number, $action) . '</body></html>';
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'site.css' => 'body{margin:0}header,footer{padding:20px;background:#333;color:#fff}.btn{display:inline-block;padding:8px;background:#06c;color:#fff}.data-blocks-engine-capture-mobile-document{display:none}@media(max-width:600px){.data-blocks-engine-capture-desktop-document{display:none}.data-blocks-engine-capture-mobile-document{display:block}}',
        'index.html' => $page('Home', 1),
        'about/index.html' => $page('About', 1),
        'work/index.html' => $page('Work', 0),
        'contact/index.html' => $page('Contact', 3, $contactHead, $contactAction),
    )))->toArray()['source_reports']['wordpress_site_plan'];
};
$footers = static fn (array $plan): array => array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'footer' === ($part['area'] ?? null)));

$failures = array();
$plan = $compile();
$slugs = array_column($footers($plan), 'slug');
if (array('footer') !== $slugs) $failures[] = 'Routes whose footer form differs only in its render-order id must share one footer part, got ' . json_encode($slugs) . '.';
foreach ($plan['templates'] as $template) if (1 === preg_match('/^page-/', (string) $template['slug'])) $failures[] = "No route needs a template of its own, got {$template['slug']}.";
$bindings = array();
foreach ($plan['runtime_declarations'] as $declaration) {
    if ('forms' !== ($declaration['type'] ?? null)) continue;
    foreach ($declaration['payload']['entities'] ?? array() as $entity) foreach ($entity['bindings'] ?? array() as $binding) $bindings[] = (string) ($binding['source_path'] ?? '');
}
if (array('wordpress-site-plan/shared/footer#footer', 'wordpress-site-plan/shared/footer#footer') !== $bindings) $failures[] = 'One form binding per device document must anchor on the shared part, got ' . json_encode($bindings) . '.';

foreach (array(
    'a stylesheet that names its form id' => $compile('<style>#form3{border:3px solid red}</style>'),
    'another form action' => $compile('', '/enquire'),
) as $case => $plan) {
    if (2 > count($footers($plan))) $failures[] = "A route with {$case} must keep a footer of its own.";
}

if (array() !== $failures) throw new RuntimeException(implode("\n", $failures));
echo "shared-footer-form-render-order-id: passed\n";
