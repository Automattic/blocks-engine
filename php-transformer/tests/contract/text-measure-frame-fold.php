<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Unpainted wrappers that only set a line of text's measure are that text
// block's own box (#4397): a capped, centred container around a column with
// gutters around a title. The box is restated on the text at every
// breakpoint, and a margin the wrappers contained becomes padding.
$compile = static function (string $css, string $body): array {
    $source = '<!doctype html><html><head><style>body,div,p,ul,li{margin:0;padding:0;border:0}' . $css . '</style></head><body>' . $body . '</body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $source)))->toArray();

    return array(
        (string) $result['serialized_blocks'],
        implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content')),
    );
};
$fail = static function (string $message, string $markup): never {
    throw new RuntimeException($message . "\n" . $markup);
};

$frame = '.frame{display:flex;width:100%;max-width:1000px;margin-left:auto;margin-right:auto}'
    . '.frame:before,.frame:after{content:"";display:table}'
    . '.gutter{display:inline;float:left;width:100%;max-width:960px;margin-left:20px;margin-right:20px}'
    . '.title{margin-bottom:60px;text-align:center}'
    . '@media (max-width:800px){.frame{display:block;max-width:600px}.gutter{display:block;float:none;box-sizing:border-box;max-width:100%;margin-left:0;margin-right:0;padding-left:16px;padding-right:16px}.title{margin-bottom:30px}}';
$body = '<main><section class="band"><div class="frame"><div class="gutter"><p class="title">One title</p></div></div><ul class="list"><li>First</li><li>Second</li></ul></section></main>';

[$markup, $css] = $compile($frame, $body);
if (preg_match('/class="wp-block-group[^"]*\b(?:frame|gutter)\b/', $markup)) {
    $fail('Wrappers that only set the title\'s measure must fold into it.', $markup);
}
if (!preg_match('/<p class="[^"]*\btitle\b[^"]*\b(be-inline-geometry-[a-f0-9]+)/', $markup, $carrier)) {
    $fail('The title must keep its classes and carry the restated box.', $markup);
}
foreach (array(
    'max-width:600px;margin:0 auto 0;padding:0 16px 30px}',
    'max-width:1000px;margin:0 auto 0;padding:0 20px 60px}',
) as $box) {
    if (!preg_match('/\.' . $carrier[1] . '[^{]*\{[^}]*' . preg_quote($box, '/') . '/', $css)) {
        $fail('The title must state the box its wrappers gave it: ' . $box, $css);
    }
}

// The folded title still takes its colour and family from Global Styles.
$source = '<!doctype html><html><head><style>body,div,p{margin:0;padding:0;border:0}' . $frame . '.title{color:#000;font-family:Sans,Arial,sans-serif}</style></head><body>' . $body . '</body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $source)))->toArray()['source_reports']['wordpress_site_plan'];
$markup = $plan['pages'][0]['canonical_block_markup'];
if (!preg_match('/<!-- wp:paragraph (\{[^\n]*?\}) --><p class="[^"]*\btitle\b/', $markup, $title) || !str_contains($title[1], 'be-inline-geometry-')
    || !isset(json_decode($title[1], true)['textColor'], json_decode($title[1], true)['fontFamily'])) {
    $fail('A folded title must keep its preset colour and family.', $markup);
}

// Anything the box cannot restate, or a rule that would stop or start
// matching, keeps the wrappers.
foreach (array(
    'painted wrapper' => array('.gutter{background-color:#eee}', $body),
    'bordered wrapper' => array('.gutter{border-top:1px solid #ccc}', $body),
    'wrapper painted at one breakpoint' => array('@media (max-width:500px){.frame{background-color:#eee}}', $body),
    'wrapper with a height' => array('.frame{min-height:200px}', $body),
    'uneven gutters' => array('.gutter{margin-left:60px}', $body),
    'capped but not centred' => array('.frame{margin-left:0;margin-right:0}', $body),
    'gutter in a unit of the viewport' => array('.gutter{margin-left:4vw;margin-right:4vw}', $body),
    'visible generated box' => array('.frame:before{content:"";display:block;height:4px}', $body),
    'negative margin the wrapper contains' => array('.title{margin-bottom:-10px}', $body),
    'box that depends on height' => array('@media (max-height:500px){.frame{max-width:300px}}', $body),
    'text styled through its wrapper' => array('.gutter>.title{color:#c00}', $body),
    'sibling styled through the wrapper' => array('.frame+.list{margin-top:9px}', $body),
    'text reached by position once unwrapped' => array('.band>p:first-child{color:#c00}', $body),
    'hover on the wrapper' => array('.frame:hover .title{color:#c00}', $body),
    'wrapper with an id' => array('', str_replace('class="gutter"', 'class="gutter" id="top"', $body)),
    'wrapper with an attribute' => array('', str_replace('class="gutter"', 'class="gutter" data-step="1"', $body)),
    'wrapper with a second child' => array('', str_replace('</p></div>', '</p><p>More</p></div>', $body)),
) as $case => [$rule, $source]) {
    [$kept] = $compile($frame . $rule, $source);
    if (!preg_match('/class="wp-block-group[^"]*\b(?:frame|gutter)\b/', $kept)) {
        $fail('The ' . $case . ' must keep its wrapper.', $kept);
    }
}

// A padded wrapper with an id absorbs a neutral child: the box that stays is
// the wrapper's, id included. A reset both boxes match is no spacing owner.
$section = '<main><div id="team" class="record" data-kind="7"><div class="inner"><p>One</p><p>Two</p></div></div><p>After</p></main>';
$record = '.record{padding-top:90px;padding-bottom:90px;background-color:#fed}';
[$markup] = $compile($record, $section);
if (!preg_match('/<div id="team" class="wp-block-group[^"]*\brecord\b[^"]*\binner\b/', $markup) || 1 !== substr_count($markup, 'id="team"')) {
    $fail('The identified wrapper must absorb its neutral child and keep its id.', $markup);
}
foreach (array(
    'child with padding of its own' => $record . '.inner{padding-top:10px}',
    'padding rule both boxes match' => $record . '.record,.inner{padding:20px}',
    'child padded at a breakpoint' => $record . '@media (max-width:500px){.inner{padding:10px}}',
    'child reached through the wrapper' => $record . '#team>.inner{padding-top:12px}',
    'text reached through the child' => $record . '#team>.inner>p{color:#c00}',
    'wrapper picked out by its data attribute' => $record . '[data-kind="7"]{color:#333}',
) as $case => $rule) {
    [$kept] = $compile($rule, $section);
    if (preg_match('/class="wp-block-group[^"]*\brecord\b[^"]*\binner\b/', $kept) || !preg_match('/class="wp-block-group[^"]*\binner\b/', $kept)) {
        $fail('The ' . $case . ' must keep its own box.', $kept);
    }
}

echo "Text measure frame fold contract passed.\n";
