<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

// A generated host keeps only the attributes its block declares, so a rule
// that tests another one must reach the host in a form the host carries.
$label = static fn (string $attributes): string => '<div class="row"><label for="t" ' . $attributes . '>Note</label><div id="t"><p>Text</p></div></div>';
$input = static fn (string $attributes): string => '<div class="row"><p>Text</p><input class="q" ' . $attributes . '></div>';
$field = static fn (string $outer, string $inner, string $caption): string => '<form class="row"><div class="outer" ' . $outer . '><div class="inner" ' . $inner . '><label for="n" ' . $caption . '>Name</label><input class="q" id="n" name="n" type="text"></div></div><div><label for="m">Mail</label><input class="q" id="m" name="m" type="email"></div><button>Send</button></form>';
$cases = array(
    // name => array(source, selector, local name of the generated host, matched element when not the host's own)
    'label value' => array($label('hide="true"'), '.row label[hide=true]', 'authored-label'),
    'label presence' => array($label('collapsed'), 'label[collapsed]', 'authored-label'),
    'label pseudo-element' => array($label('mark="x"'), 'label[mark]::after', 'authored-label'),
    'label kept and dropped' => array($label('data-role="a" hide="true"'), 'label[data-role=a][hide=true]', 'authored-label'),
    'label kept beside a dropping host' => array($label('title="a" hide="true"') . '<p title="a" hide="true">Text</p>', '[title=a][hide=true]', 'authored-label'),
    'input value' => array($input('type="range" kind="big"'), 'input[kind=big]', 'authored-input'),
    'input presence' => array($input('type="range" wide'), 'input[wide]', 'authored-input'),
    'input data' => array($input('type="range" data-kind="big"'), 'input[data-kind=big]', 'authored-input'),
    'input kept and dropped' => array($input('type="checkbox" checked kind="big"'), 'input[checked][kind=big]', 'authored-input'),
    'input kept beside a dropping host' => array($input('type="range" kind="big"') . '<div type="range" kind="big"><p>Text</p></div>', '[type=range][kind=big]', 'authored-input'),
    'indicator value' => array('<div class="row"><progress kind="big" value="1" max="2"></progress></div>', 'progress[kind=big]', 'authored-input', 'progress'),
    'input label' => array($field('', '', 'kind="cap"'), 'label[kind=cap]', 'authored-input', 'label'),
    'shell outer wrapper' => array($field('onfocus="a()" kind="k"', '', ''), '.outer[onfocus]', 'layout-shell', 'div'),
    'shell inner wrapper' => array($field('kind="k"', 'onfocus="a()" kind="k"', ''), '.inner[onfocus]', 'layout-shell', 'div'),
    'shell ancestor' => array($field('onfocus="a()" kind="k"', '', 'kind="cap"'), '.outer[onfocus] label[kind=cap]', 'authored-input', 'label'),
);
$failures = array();
foreach ( $cases as $name => $case ) {
    list($html, $selector, $host) = $case;
    $tag = $case[3] ?? substr($host, strlen('authored-'));
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="s.css"></head><body><main>' . $html . '</main></body></html>',
        's.css' => '.q{border:1px solid red}' . $selector . '{outline:7px solid red}',
    )))->toArray();
    $markup = (string) ($result['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'] ?? '');
    if ( 1 !== preg_match('~<!-- wp:[a-z0-9-]+/' . $host . ' ~', $markup) ) {
        $failures[] = "{$name}: the source element is no {$host} host\n{$markup}";
        continue;
    }
    $dom = new DOMDocument();
    $dom->loadHTML('<?xml encoding="utf-8" ?>' . $markup, LIBXML_NOERROR | LIBXML_NOWARNING);
    $elements = iterator_to_array($dom->getElementsByTagName($tag));
    $css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === $asset['kind']), 'content'));
    preg_match_all('/([^{}]+)\{outline:7px solid red/', $css, $rules);
    $matched = false;
    foreach ( $rules[1] as $prelude ) {
        foreach ( CssStylesheetTransformer::splitSelectorList(trim($prelude)) ?? array() as $arm ) {
            $parsed = CssSelectorMatcher::parse((string) preg_replace('/::after$/', '', trim($arm)));
            $matched = $matched || ( $parsed['supported'] && array() !== CssSelectorMatcher::filterMatching($elements, $parsed) );
        }
    }
    if ( ! $matched ) {
        $failures[] = "{$name}: no projected arm of {$selector} matches the host\n" . implode("\n", $rules[1]) . "\n{$markup}";
    }
}
if ( $failures ) {
    fwrite(STDERR, implode("\n\n", $failures) . "\n");
    exit(1);
}
echo 'Generated host attribute state passed: ' . count($cases) . " cases\n";
