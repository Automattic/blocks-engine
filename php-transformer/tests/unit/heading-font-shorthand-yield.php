<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;

// `.card h3{font:500 21px/1.3 var(--serif)}` restates the face Global Styles
// gives the heading element. The family yields to Global Styles; everything
// else the shorthand sets or resets keeps rendering. Each case runs twice:
// with authored selectors, and with a capture's rule-match table, which
// compiles `.card h3` to `.be-m-<hash>:not(be-m-<hash>)` and so hides the
// heading type from the rule.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException('heading-font-shorthand-yield: ' . $message);
};
$body = '<body data-blocks-engine-node-id="n2"><main data-blocks-engine-node-id="n3">'
    . '<section class="hero" data-blocks-engine-node-id="n4"><h1 data-blocks-engine-node-id="n5">One</h1></section><h2 data-blocks-engine-node-id="n6">Two</h2>'
    . '<div class="card" data-blocks-engine-node-id="n7"><h3 data-blocks-engine-node-id="n8">Three</h3><p data-blocks-engine-node-id="n9">Text</p></div>'
    . '<p class="note" data-blocks-engine-node-id="n10">Note</p><p class="face" data-blocks-engine-node-id="n11">Face</p><h3 class="face" data-blocks-engine-node-id="n12">Four</h3>'
    . '</main></body>';
$matches = array(
    'body' => array('n2'), '.hero h1' => array('n5'), 'h2' => array('n6'), '.card h3' => array('n8'),
    '.note' => array('n10'), '.face' => array('n11', 'n12'), 'main h3' => array('n8', 'n12'),
);
$base = array(':root{--serif:Georgia,serif}', 'body{font:14px Arial,sans-serif}', '.hero h1,h2{font-family:var(--serif);font-weight:400}', '.note{font:italic 13px var(--serif)}', '.face{font:700 20px/1.1 var(--serif)}');
$card = '.card h3{font:italic 500 21px/1.3 var(--serif);letter-spacing:1px}';

/** @return list<array{0:string,1:string}> Selector and declarations of every emitted author rule, media conditions prefixed. */
$compile = static function (array $rules, bool $compiled, bool $owned = true) use ($body, $matches, $assert): array {
    $html = '<!doctype html><html><head><title>Home</title><style data-blocks-engine-node-id="n1">' . implode('', $rules) . '</style></head>' . $body . '</html>';
    $files = array(array('path' => 'index.html', 'kind' => 'html', 'content' => $html));
    if ($compiled) {
        $table = array('schema' => BoxTree::RULE_MATCHES_SCHEMA, 'sheets' => array(array('owner' => 'n1', 'inline' => 0)), 'rules' => array(), 'viewports' => array('desktop' => array()));
        foreach ($rules as $index => $rule) {
            $media = 1 === preg_match('/^@media([^{]*)\{(.*)\}$/', $rule, $parts);
            $selector = strstr($media ? $parts[2] : $rule, '{', true);
            $arms = explode(',', $selector);
            $table['rules'][] = array('sheet' => 0, 'path' => $media ? array($index, 0) : array($index), 'selector' => $selector, 'selectors' => array_map(static fn(string $arm): array => array('text' => $arm), $arms))
                + ($media ? array('conditions' => array('@media' . $parts[1])) : array());
            $table['viewports']['desktop'][] = array_map(static fn(string $arm): array => $matches[$arm] ?? array(), $arms);
        }
        $box = array('children' => array(), 'viewports' => array('desktop' => array('border_box' => array('x' => 0, 'y' => 0, 'width' => 10, 'height' => 10), 'used_styles' => array())));
        $files[] = array('path' => 'box-tree/index.json', 'kind' => 'json', 'content' => (string) json_encode(array(
            'schema' => BoxTree::SCHEMA, 'source_path' => 'index.html', 'source_hash' => hash('sha256', $html), 'viewports' => array('desktop' => array('width' => 1440, 'height' => 900)),
            'nodes' => array_fill_keys(array_map(static fn(int $id): string => 'n' . $id, range(1, 12)), $box), 'rule_matches' => $table,
        )));
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    foreach ($plan['writes'] as $write) {
        if ('theme.json' === $write['target_path']) $heading = json_decode($write['payload']['data'], true)['styles']['elements']['heading']['typography']['fontFamily'] ?? null;
    }
    // A conditional heading face withholds the default altogether.
    if ($owned) $assert('var:preset|font-family|heading' === ($heading ?? null), 'Global Styles owns the heading face: ' . json_encode($heading ?? null));
    $css = implode("\n", array_column($plan['assets'], 'content'));
    $assert($compiled === str_contains($css, '.be-m-'), 'the rule-match table compiles selectors');
    preg_match_all('/(@media[^{]*\{)?([^{}]+)\{([^{}]*)\}/', $css, $found, PREG_SET_ORDER);
    return array_map(static fn(array $rule): array => array($rule[1] . trim($rule[2]), $rule[3]), $found);
};
$arm = static function (string $selector, bool $compiled): string {
    if (!$compiled) return $selector;
    $class = 'be-m-' . substr(hash('sha256', $selector), 0, 10);
    return '.' . $class . (str_contains($selector, ' ') ? ':not(' . $class . ')' : '');
};
/** Declarations of the rules whose selector list has the arm. */
$declared = static fn(array $rules, string $arm): string => implode(';', array_column(array_filter($rules, static fn(array $rule): bool => in_array($arm, explode(',', $rule[0]), true)), 1));
$guard = ':not(:where(h1,h2,h3,h4,h5,h6))';

$keptLonghands = array('font-style:italic', 'font-variant:normal', 'font-weight:500', '21px', 'line-height:1.3', 'letter-spacing:1px');
$cases = array(
    'restated heading face' => array(array($card), true, $keptLonghands),
    'resets the shorthand implies' => array(array('body{font-feature-settings:"ss01";font-stretch:75%}', $card), true, array_merge($keptLonghands, array('font-feature-settings:normal', 'font-stretch:normal'))),
    'same face in a media condition' => array(array($card, '@media (max-width:600px){.card h3{font:600 17px/1.2 var(--serif)}}'), true, $keptLonghands),
    '!important' => array(array(str_replace('var(--serif)', 'var(--serif) !important', $card)), false, array()),
    'competing face' => array(array('main h3{font-family:"Courier New",monospace}', $card), false, array()),
    'competing face in a media condition' => array(array('@media (max-width:600px){main h3{font-family:"Courier New",monospace}}', $card), false, array()),
    'another face' => array(array(str_replace('var(--serif)', '"Courier New",monospace', $card)), false, array()),
);
foreach (array(false, true) as $compiled) {
    foreach ($cases as $case => [$extra, $yields, $kept]) {
        $case .= $compiled ? ' (compiled selectors)' : ' (authored selectors)';
        $rules = $compile(array_merge($base, $extra), $compiled, $yields);
        $css = json_encode($rules, JSON_UNESCAPED_SLASHES);
        $heading = $declared($rules, $arm('.card h3', $compiled));
        $assert('' !== $heading, $case . ': the card heading rule is emitted: ' . $css);
        $states = 1 === preg_match('/(?:^|;)font(?:-family)?:/', $heading);
        $assert($yields !== $states, $case . ($yields ? ': the family yields to Global Styles: ' : ': the rule keeps its family: ') . $heading);
        foreach ($kept as $declaration) $assert(str_contains($heading, $declaration), $case . ': keeps ' . $declaration . ': ' . $heading);
        // A shorthand proven to style no heading is not rewritten.
        $assert(str_starts_with($declared($rules, $arm('.note', $compiled)), 'font:italic 13px '), $case . ': a paragraph keeps its shorthand: ' . $css);
        if (str_contains($case, 'same face in a media')) {
            $assert(1 === preg_match('/@media[^"]*","font:600 17px\/1\.2 /', (string) $css), $case . ': the conditional rule keeps its shorthand: ' . $css);
        }
    }
    $rules = $compile(array_merge($base, array($card)), $compiled);
    // A longhand on a compiled heading selector yields like the authored one.
    $assert(!str_contains($declared($rules, $arm('.hero h1', $compiled)), 'font-family'), 'a longhand yields' . ($compiled ? ' (compiled)' : ''));
    // A class on a heading and a paragraph keeps its family off headings only.
    $face = $arm('.face', $compiled);
    $assert(!str_contains($declared($rules, $face), 'font-family') && str_contains($declared($rules, $face), 'font-weight:700'), 'a shared class yields on headings: ' . json_encode($rules));
    $guarded = implode(';', array_column(array_filter($rules, static fn(array $rule): bool => $rule[0] === $face . $guard), 1));
    $assert(str_contains($guarded, 'font-family:'), 'a shared class keeps its family on other elements: ' . json_encode($rules));
}
echo "Heading font shorthand yield passed\n";
