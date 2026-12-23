<?php
declare(strict_types=1);

/**
 * Every route's footer holds the same sign-up form, whose server writes a new
 * anti-forgery token into a hidden input on every page view, and whose captcha
 * token a script had filled on only one route. Neither value describes the
 * form, so the routes share one footer part and one form entity. A hidden
 * value that does describe the form, a different link and different copy still
 * keep a route's footer its own.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$failures = array();
$routes = array('index.html' => 'Home', 'about/index.html' => 'About', 'contact/index.html' => 'Contact', 'prices/index.html' => 'Prices', 'help/index.html' => 'Help');
$compile = static function (array $devices, callable $footer) use ($routes): array {
    $files = array(array('path' => 'site.css', 'content' => 'body{margin:0}header,footer{padding:20px;background:#333;color:#fff}'));
    foreach ($routes as $path => $title) {
        $documents = '';
        foreach ($devices as $device) {
            $document = '<header><nav><a href="/">Home</a> <a href="/about/">About</a> <a href="/contact/">Contact</a> <a href="/prices/">Prices</a> <a href="/help/">Help</a></nav></header>'
                . '<main><h1>' . $title . '</h1><p>Body text for ' . $title . '.</p></main>' . $footer($title, $device);
            $documents .= '' === $device ? $document : '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-device-document="' . $device . '" data-blocks-engine-capture-document-scope="">' . $document . '</div>';
        }
        $files[] = array('path' => $path, 'content' => '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>' . $title . '</title><link rel="stylesheet" href="/site.css"></head><body>' . $documents . '</body></html>', 'metadata' => array('post_type' => 'page'));
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'] ?? null;
    if (!is_array($plan)) throw new RuntimeException('The site plan must compose.');
    WordPressSitePlan::assertValid($plan);
    return $plan;
};
$form = static fn (string $title, string $device, string $view = 'signup', string $link = '/terms/', string $copy = '© 2026 Example Co.'): string => '<footer><p>' . $copy . ' <a href="' . $link . '">Terms</a></p><form action="/subscribe" method="post">'
    . '<input type="hidden" name="__RequestVerificationToken" value="' . rtrim(strtr(base64_encode(hash('sha256', $title . $device, true)), '+/', '-_'), '=') . '1">'
    . '<input type="hidden" name="captchaToken" value="' . ('About' === $title ? str_repeat('0cAFcWeA7x', 20) : '') . '">'
    . '<input type="hidden" name="view" value="' . $view . '">'
    . '<label for="email' . $device . '">Email</label><input id="email' . $device . '" type="email" name="email"><button type="submit">Subscribe</button></form></footer>';
$state = static function (array $plan): array {
    $parts = array_filter($plan['template_parts'], static fn (array $part): bool => 'footer' === ($part['area'] ?? null) && str_contains((string) $part['canonical_block_markup'], 'Subscribe'));
    $inline = array_filter($plan['pages'], static fn (array $page): bool => str_contains((string) $page['canonical_block_markup'], 'Subscribe'));
    $forms = 0;
    foreach ($plan['runtime_declarations'] as $declaration) if ('forms' === ($declaration['type'] ?? null)) $forms += count($declaration['payload']['entities'] ?? array());
    return array('parts' => count($parts), 'inline' => array_values(array_column($inline, 'source_path')), 'forms' => $forms, 'markup' => implode('', array_column($parts, 'canonical_block_markup')));
};

foreach (array('single document' => array(''), 'device documents' => array('desktop', 'mobile')) as $mode => $devices) {
    $shared = $state($compile($devices, $form));
    if (1 !== $shared['parts'] || array() !== $shared['inline']) $failures[] = "{$mode}: routes whose forms differ only by request tokens must share one footer part, got {$shared['parts']} parts and inline footers on " . json_encode($shared['inline']) . '.';
    if (count($devices) !== $shared['forms']) $failures[] = "{$mode}: the shared part must carry one form entity per device copy, got {$shared['forms']}.";
    foreach (array('© 2026 Example Co.', '/terms/', 'name="view"', 'name="email"') as $kept) if (!str_contains($shared['markup'], $kept)) $failures[] = "{$mode}: the shared part must keep {$kept}.";
    foreach (array(
        'hidden value' => static fn (string $title, string $device): string => $form($title, $device, 'Prices' === $title ? 'quote' : 'signup'),
        'link' => static fn (string $title, string $device): string => $form($title, $device, 'signup', 'Prices' === $title ? '/refunds/' : '/terms/'),
        'copy' => static fn (string $title, string $device): string => $form($title, $device, 'signup', '/terms/', 'Prices' === $title ? 'Prices include tax.' : '© 2026 Example Co.'),
    ) as $difference => $footer) {
        $plan = $compile($devices, $footer);
        $all = implode('', array_merge(array_column($plan['pages'], 'canonical_block_markup'), array_column($plan['template_parts'], 'canonical_block_markup')));
        $copies = $state($plan);
        if (2 !== $copies['parts'] + count($copies['inline'])) $failures[] = "{$mode}: a different {$difference} must keep that route's footer apart, got {$copies['parts']} parts and " . json_encode($copies['inline']) . '.';
        $own = array('hidden value' => 'quote', 'link' => '/refunds/', 'copy' => 'Prices include tax.')[$difference];
        if (!str_contains($all, $own)) $failures[] = "{$mode}: the route's own {$difference} must survive.";
    }
}

// One route's own stylesheet restyles the form, so its entity is not the shared
// part's. That lone route's footer moves into a part of its own; it does not
// stay in page content.
$restyled = $compile(array('desktop', 'mobile'), static fn (string $title, string $device): string => ('Prices' === $title ? '<style>footer form button{padding:21px}</style>' : '') . $form($title, $device));
$copies = $state($restyled);
if (2 !== $copies['parts'] || array() !== $copies['inline']) $failures[] = "a lone route whose form is restyled must get its own footer part, got {$copies['parts']} parts and " . json_encode($copies['inline']) . '.';
if (array() !== array_filter($restyled['diagnostics'], static fn (array $diagnostic): bool => 'wordpress_site_plan_shell_retained_runtime_binding' === ($diagnostic['code'] ?? null))) $failures[] = 'a footer that moved into its own part must not be reported as page-owned.';

// Two routes share a second footer design: they share its one variant part.
$variants = $compile(array('desktop', 'mobile'), static fn (string $title, string $device): string => $form($title, $device, 'signup', in_array($title, array('Contact', 'Prices'), true) ? '/refunds/' : '/terms/'));
$copies = $state($variants);
if (2 !== $copies['parts'] || array() !== $copies['inline']) $failures[] = "routes sharing a second footer design must share one variant part, got {$copies['parts']} parts and " . json_encode($copies['inline']) . '.';

if (array() !== $failures) {
    fwrite(STDERR, "Shared footer form request token contract failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "Shared footer form request token contract passed.\n";
