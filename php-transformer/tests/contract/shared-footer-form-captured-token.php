<?php
declare(strict_types=1);

/**
 * Every route's footer holds the same sign-up form. Its server writes a new
 * anti-forgery token into a hidden input on every page view, and the capture
 * restates that value in the control's observed state. The capture recorded a
 * box tree for some routes only, so only their copies of the form carry
 * rule-match classes. Neither difference describes the footer: every route
 * shares one footer part and one form entity. The server also counts the forms
 * on a page, so the same form's id ends in another number where more precede it.
 * That holds on a route whose number no other route has. A hidden value that does
 * describe the form still keeps a route's footer its own.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\SourceShells;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;

$routes = array('index.html' => 'Home', 'about/index.html' => 'About', 'contact/index.html' => 'Contact', 'prices/index.html' => 'Prices', 'help/index.html' => 'Help');
$state = static fn (string $type, string $value): string => ' ' . CaptureEvidence::NATIVE_CONTROL_STATE . '="' . htmlspecialchars((string) json_encode(array('version' => 1, 'kind' => 'input', 'rendered' => 'hidden' !== $type, 'type' => $type, 'value' => $value, 'defaultValue' => $value, 'checked' => false, 'defaultChecked' => false, 'indeterminate' => false)), ENT_QUOTES) . '"';
$input = static fn (string $id, string $type, string $name, string $value, string $class = ''): string => '<input' . ('' === $class ? '' : ' class="' . $class . '"') . ' type="' . $type . '" name="' . $name . '" value="' . $value . '" data-blocks-engine-node-id="' . $id . '"' . $state($type, $value) . '>';

/**
 * @param list<string> $boxed Routes captured with a box tree.
 * @param callable(string): string $view The hidden view name per route title.
 * @return array{parts: int, inline: list<string>, forms: int}
 */
$compile = static function (array $boxed, callable $view) use ($routes, $input): array {
    $files = array('site.css' => 'footer{padding:20px;background:#333;color:#fff}.field{padding:8px;border:1px solid #999}');
    foreach ($routes as $path => $title) {
        $token = rtrim(strtr(base64_encode(hash('sha256', $title, true)), '+/', '-_'), '=') . '1';
        $files[$path] = '<!doctype html><html lang="en" data-blocks-engine-node-id="h"><head data-blocks-engine-node-id="hd"><title>' . $title . '</title><link rel="stylesheet" href="/site.css" data-blocks-engine-node-id="s"></head><body data-blocks-engine-node-id="b">'
            . '<main data-blocks-engine-node-id="mn"><h1 data-blocks-engine-node-id="t">' . $title . '</h1><p data-blocks-engine-node-id="p">Body text for ' . $title . '.</p></main>'
            . '<footer data-blocks-engine-node-id="f"><p data-blocks-engine-node-id="fp">Example Co.</p><form id="form' . (array('Home' => 0, 'Help' => 0, 'Contact' => 3)[$title] ?? 1) . '" action="/subscribe" method="post" data-blocks-engine-node-id="fm">'
            . $input('i1', 'hidden', '__RequestVerificationToken', $token) . $input('i2', 'hidden', 'view', $view($title)) . $input('i3', 'text', 'email', '', 'field')
            . '<button type="submit" data-blocks-engine-node-id="bt">Subscribe</button></form></footer></body></html>';
        if (!in_array($path, $boxed, true)) continue;
        $sidecar = box_tree_fixture_sidecar($path, $files[$path], array_fill_keys(array('h', 'hd', 's', 'b', 'mn', 't', 'p', 'f', 'fp', 'fm', 'i1', 'i2', 'i3', 'bt'), array()));
        $tree = json_decode($sidecar['content'], true, 512, JSON_THROW_ON_ERROR);
        $matches = array(array(array('i3')));
        $tree['rule_matches'] = array(
            'schema' => BoxTree::RULE_MATCHES_SCHEMA,
            'sheets' => array(array('owner' => 's', 'href' => '/site.css')),
            'rules' => array(array('sheet' => 0, 'path' => array(1), 'selector' => '.field', 'selectors' => array(array('text' => '.field')))),
            'viewports' => array('desktop' => $matches, 'mobile' => $matches),
        );
        $files[$sidecar['path']] = (string) json_encode($tree, JSON_THROW_ON_ERROR);
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    $forms = 0;
    foreach ($plan['runtime_declarations'] as $declaration) if ('forms' === ($declaration['type'] ?? null)) $forms += count($declaration['payload']['entities'] ?? array());
    $markup = implode('', array_column($plan['template_parts'], 'canonical_block_markup'));
    return array(
        'parts' => count(array_filter($plan['template_parts'], static fn (array $part): bool => 'footer' === ($part['area'] ?? null))),
        'inline' => array_values(array_column(array_filter($plan['pages'], static fn (array $page): bool => str_contains((string) $page['canonical_block_markup'], 'Example Co.')), 'source_path')),
        'forms' => $forms,
        'compiled' => str_contains($markup, BoxTree::RULE_MATCH_CLASS_PREFIX),
    );
};

$failures = array();
$signup = static fn (string $title): string => 'signup';
foreach (array('no box tree' => array(), 'a box tree on every route' => array_keys($routes), 'a box tree on some routes' => array('index.html', 'contact/index.html')) as $label => $boxed) {
    $got = $compile($boxed, $signup);
    if (array('parts' => 1, 'inline' => array(), 'forms' => 1, 'compiled' => array() !== $boxed) !== $got) $failures[] = "{$label}: every route must share one footer part and one form, got " . json_encode($got) . '.';
}
$got = $compile(array(), static fn (string $title): string => 'Prices' === $title ? 'quote' : 'signup');
if (2 !== $got['parts'] + count($got['inline'])) $failures[] = 'a different hidden view name must keep its footer apart, got ' . json_encode($got) . '.';

// The number is a count only while nothing names the id.
$form = '<footer><form class="f" id="form3"></form></footer>';
foreach (array(
    'an unnamed id' => array($form, array('#form31{color:red}'), '<footer><form class="f" id="form"></form></footer>'),
    'an id a stylesheet names' => array($form, array('#form3{color:red}'), $form),
    'an id the document names' => array($form . '<button form="form3">Send</button>', array(), $form),
) as $label => [$document, $stylesheets, $expected]) {
    $identity = SourceShells::withoutCountedFormIds($form, $document, $stylesheets);
    if ($expected !== $identity) $failures[] = "{$label}: got {$identity}.";
}

if (array() !== $failures) {
    fwrite(STDERR, "Shared footer form captured token contract failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "Shared footer form captured token contract passed.\n";
