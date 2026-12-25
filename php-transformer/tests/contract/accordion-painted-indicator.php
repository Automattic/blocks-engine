<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// #7895: the reduced page. Each summary ends in an empty indicator whose
// bordered circle is its own box and whose `+`/`−` bars are its `::before` and
// `::after`; `details[open]` fills the circle and turns the vertical bar. The
// renamed variant guards against depending on the page's class names.
$fixture = <<<'HTML'
<style>
.faq details{border-bottom:1px solid #ccd7c9}
.faq summary{display:flex;justify-content:space-between;align-items:center;gap:20px;min-height:66px;padding:22px 0;font-size:16px;line-height:1.5;list-style:none;cursor:pointer}
.faq summary::-webkit-details-marker{display:none}
.toggle{width:26px;height:26px;color:#244b3c;border:1px solid #a9bead;border-radius:50%;flex:none;position:relative}
.toggle:before,.toggle:after{content:"";background:currentColor;height:2px;position:absolute;top:11px;left:7px;right:7px}
.toggle:after{transform:rotate(90deg)}
details[open] .toggle{background:#244b3c;color:#fff}
details[open] .toggle:after{transform:rotate(0)}
</style>
<main><div class="faq">
<details><summary>Question one?<span class="toggle" aria-hidden="true"></span></summary><p>Answer one.</p></details>
<details><summary>Question two?<span class="toggle" aria-hidden="true"></span></summary><p>Answer two.</p></details>
</div></main>
HTML;

foreach (array('issue fixture' => $fixture, 'renamed indicator' => str_replace(array('toggle', 'faq'), array('state-mark', 'accordion'), $fixture)) as $name => $html) {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $markup = (string) $result['serialized_blocks'];
    $css = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $result['assets'] ?? array()));
    $assert = static function (bool $condition, string $message) use ($name): void {
        if (!$condition) throw new RuntimeException($name . ': ' . $message);
    };
    $assert(2 === substr_count($markup, '<!-- wp:accordion-heading '), 'both rows are editable core accordion headings');
    $assert(1 === preg_match('/blocks-engine-accordion-toggle-[a-f0-9]+/', $markup, $match), 'heading carries a toggle presentation marker');
    $toggle = '.wp-block-accordion-heading.' . $match[0] . '>.wp-block-accordion-heading__toggle';
    $icon = $toggle . '>.wp-block-accordion-heading__toggle-icon';
    $openIcon = $toggle . '[aria-expanded="true"]>.wp-block-accordion-heading__toggle-icon';
    $rule = static function (string $selector) use ($css): ?string {
        return 1 === preg_match('/(?:^|[}\n])' . preg_quote($selector, '/') . '\{([^}]*)\}/', $css, $found) ? $found[1] : null;
    };

    $assert(!str_contains($css, $icon . '{display:none}'), 'core icon slot is not hidden');
    $box = (string) $rule($icon);
    foreach (array('width:26px', 'height:26px', 'border:1px solid #a9bead', 'border-radius:50%', 'color:#244b3c', 'flex:none', 'font-size:0') as $declaration) {
        $assert(str_contains($box, $declaration), 'closed indicator box restates ' . $declaration);
    }
    $open = (string) $rule($openIcon);
    $assert(str_contains($open, 'background:#244b3c') && str_contains($open, 'color:#fff'), 'open state fills the indicator');
    foreach (array('before', 'after') as $pseudo) {
        $bar = (string) $rule($icon . '::' . $pseudo);
        foreach (array('content:""', 'background:currentColor', 'height:2px', 'position:absolute', 'top:11px', 'left:7px', 'right:7px') as $declaration) {
            $assert(str_contains($bar, $declaration), $pseudo . ' bar restates ' . $declaration);
        }
    }
    $assert(str_contains((string) $rule($icon . '::after'), 'transform:rotate(90deg)'), 'closed vertical bar draws the plus');
    $assert('transform:rotate(0)' === $rule($openIcon . '::after'), 'open state turns the plus into a minus');
    $assert(null === $rule($openIcon . '::before'), 'unchanged bar states no open rule');
}

// Two icon font glyphs without `aria-hidden`, one per state. The slot paints
// them, so the label must not, and it draws them in their own font.
$row = static fn (string $name): string => '<div class="item"><h3><button type="button" aria-expanded="false" aria-controls="' . $name . '">' . $name . ' <i class="glyph up"></i> <i class="glyph down"></i></button></h3><div id="' . $name . '" class="panel" hidden><p>Body</p></div></div>';
$html = '<style>.glyph{font-family:"Icon Font";font-weight:900;line-height:1}.down:before{content:"\25BC"}.up:before{content:"\25B2"}.list i{font-size:24px}'
    . '.list button[aria-expanded=false] .up,.list button[aria-expanded=true] .down{display:none}.panel[hidden]{display:none}</style>'
    . '<main><div class="list accordion">' . $row('One') . $row('Two') . '</div></main>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$css = implode("\n", array_column($result['assets'], 'content'));
$glyph = static fn (string $state): string => 1 === preg_match('/__toggle' . preg_quote($state, '/') . '>\.wp-block-accordion-heading__toggle-icon::before\{([^}]*)\}/', $css, $found) ? $found[1] : '';
if (!str_contains((string) $result['serialized_blocks'], '__toggle-title">One</span>')) {
    throw new RuntimeException('the label holds only its text; the slot paints the icon');
}
foreach (array('content:"\25BC"', 'font-family:"Icon Font"', 'font-weight:900', 'font-size:24px', 'line-height:1') as $declaration) {
    if (!str_contains($glyph(''), $declaration)) throw new RuntimeException('closed glyph restates ' . $declaration . ', got ' . $glyph(''));
}
if ('content:"\25B2"' !== $glyph('[aria-expanded="true"]')) {
    throw new RuntimeException('the open state shows the source open glyph, got ' . $glyph('[aria-expanded="true"]'));
}

// Two empty bars laid over each other in an empty wrapper draw the indicator.
// The slot paints both, so core's `+` and a second icon in the label must not.
$bars = static function (string $wrapper, string $bar, string $outer = '') : array {
    $row = static fn (string $name): string => '<div class="item"><div id="h' . $name . '"><button type="button" class="head collapsed" aria-expanded="false" aria-controls="' . $name . '"><strong>' . $name . '</strong> ' . ('' === $outer ? '' : '<span style="' . $outer . '">') . '<span class="mark"><span class="bar"></span> <span class="bar"></span></span>' . ('' === $outer ? '' : '</span>') . '</button></div><div id="' . $name . '" class="panel" hidden><p>Body</p></div></div>';
    $html = '<style>.head{display:flex;justify-content:space-between}.panel[hidden]{display:none}.mark{width:10px;height:10px;' . $wrapper . '}.bar{display:block;' . $bar . 'width:10px;height:1px;margin-top:4px;background-color:#123;opacity:1}'
        . '.bar:last-child{opacity:0;transform:rotate(-90deg)}.collapsed .bar:last-child{opacity:1;transform:rotate(90deg)}</style><main><div class="list accordion">' . $row('One') . $row('Two') . '</div></main>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $css = implode("\n", array_column($result['assets'], 'content'));
    $slot = static fn (string $state): string => 1 === preg_match('/__toggle' . preg_quote(str_contains($state, '[') ? '[aria-expanded="true"]' : '', '/') . '>\.wp-block-accordion-heading__toggle-icon' . preg_quote(str_replace('[open]', '', $state), '/') . '\{([^}]*)\}/', $css, $found) ? $found[1] : '';

    return array((string) $result['serialized_blocks'], $slot);
};
[$markup, $slot] = $bars('', 'position:absolute;');
if (!str_contains($markup, '__toggle-title"><strong>One</strong></span>')) {
    throw new RuntimeException('the label drops the bars the slot paints: ' . $markup);
}
foreach (array('' => array('width:10px', 'height:10px', 'font-size:0'), '::before' => array('content:""', 'position:absolute', 'height:1px', 'margin-top:4px', 'background-color:#123'), '::after' => array('content:""', 'transform:rotate(90deg)', 'opacity:1'), '[open]::after' => array('opacity:0', 'transform:rotate(-90deg)')) as $state => $declarations) {
    foreach ($declarations as $declaration) {
        if (!str_contains($slot($state), $declaration)) throw new RuntimeException('bar indicator ' . $state . ' restates ' . $declaration . ', got ' . $slot($state));
    }
}
// The slot cannot place bars that flow, or whose offsets an outer box measures.
foreach (array('in-flow bars' => '', 'offset from an outer box' => 'position:absolute;top:3px;') as $case => $placement) {
    if (str_contains($bars('', $placement)[1]('::after'), 'rotate(90deg)')) throw new RuntimeException($case . ' must not become generated boxes');
}
if (!str_contains($bars('position:relative;', 'position:absolute;top:3px;')[1]('::after'), 'top:3px')) {
    throw new RuntimeException('a positioned wrapper places its own bars');
}
// A wrapper that fills the icon's box takes that box's size and places its
// bars; on the slot a percentage would measure the whole toggle.
$filled = $bars('width:100%;height:100%;display:flex;align-items:center;justify-content:center;', 'position:absolute;', 'position:relative;width:14px;height:14px')[1]('');
foreach (array('width:14px', 'height:14px', 'display:flex', 'align-items:center') as $declaration) {
    if (!str_contains($filled, $declaration)) throw new RuntimeException('an indicator that fills its box restates ' . $declaration . ', got ' . $filled);
}
// Empty painted elements at the edges of a row are its dividing lines. The item
// block saves only a heading and a panel, so its borders draw them.
$lined = static function (string $line, string $item = '') : string {
    $row = static fn (string $name): string => '<div class="item"><i class="line first"></i><button type="button" class="head" aria-expanded="false" aria-controls="' . $name . '">' . $name . '</button><div id="' . $name . '" class="panel" hidden><p>Body</p></div><div class="line"></div></div>';
    $html = '<style>.item{' . $item . '}.panel[hidden]{display:none}.line{height:1px;background-color:#123;' . $line . '}.first{display:none}</style><main><div class="list accordion">' . $row('One') . $row('Two') . '</div></main>';

    return (string) (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['serialized_blocks'];
};
$markup = $lined('');
if (2 !== substr_count($markup, 'border-bottom-color:#123;border-bottom-style:solid;border-bottom-width:1px') || str_contains($markup, 'border-top')) {
    throw new RuntimeException('a row keeps the line at its end and not the hidden one at its start: ' . $markup);
}
foreach (array('faded line' => array('opacity:.2'), 'short line' => array('width:40px'), 'padded row' => array('', 'padding:8px')) as $case => $css) {
    if (str_contains($lined(...$css), 'border-bottom')) throw new RuntimeException($case . ' is not the row border');
}

// #4870: the control, or the heading around it, draws the indicator with its own
// `::before`/`::after`. Core's toggle must generate the same box, closed and
// open, without core's `+`. A box that paints nothing, or decorates the row,
// leaves core's icon as it was.
$chevron = 'content:"";position:absolute;right:4px;top:50%;width:8px;height:8px;border-right:2px solid;border-bottom:2px solid;transform:translateY(-70%) rotate(45deg)';
$cases = array(
    // name => array(CSS, wrapper tag, closed ::after, open ::after, toggle declarations, toggle's `::before`); null keeps core's icon.
    'border chevron' => array('.q{position:relative;padding-right:36px}.q::after{' . $chevron . '}', '', $chevron, '', array('position:relative', 'padding-right:36px')),
    'text glyph' => array('.q{display:flex;width:100%;justify-content:space-between}.q::after{content:"\25BC";font-size:.8em}', '', 'content:"\25BC";font-size:.8em', '', array('display:flex', 'justify-content:space-between')),
    'open state by attribute' => array('.q::after{content:"+";float:right}.q[aria-expanded=true]::after{content:"\2212"}', '', 'content:"+";float:right', 'content:"\2212"', array('display:block')),
    'open state by row class' => array('.q{position:relative}.q::after{' . $chevron . '}.item.open .q::after{transform:rotate(225deg)}', '', $chevron, 'transform:rotate(225deg)', array('position:relative')),
    'crossed bars' => array('.q::before,.q::after{content:"";width:12px;height:2px;background:#123}.q::after{transform:rotate(90deg)}.q[aria-expanded=true]::after{transform:none}', '', 'content:"";width:12px;height:2px;background:#123;transform:rotate(90deg)', 'transform:none', array(), 'content:"";width:12px;height:2px;background:#123'),
    'heading around the control' => array('h3{position:relative}h3::after{' . $chevron . '}', 'h3', $chevron, '', array('overflow:visible')),
    'empty content' => array('.q::after{content:""}', '', null),
    'no content' => array('.q::after{' . substr($chevron, strlen('content:"";')) . '}', '', null),
    'hidden box' => array('.q::after{' . $chevron . ';display:none}', '', null),
    'clearfix' => array('.q::after{content:"";display:table;clear:both}', '', null),
    'full-width underline' => array('.q{position:relative}.q::after{content:"";position:absolute;left:0;bottom:0;width:100%;height:2px;background:#123}.q[aria-expanded=true]::after{background:#456}', '', null),
    'bullet' => array('.q::after{content:"";width:8px;height:8px;border-radius:50%;background:#123}.q[aria-expanded=true]::after{background:#456}', '', null),
);
foreach ($cases as $case => $row) {
    [$style, $wrapper, $closed] = $row;
    $item = static fn (string $name): string => '<div class="item">' . ('' === $wrapper ? '' : "<$wrapper>") . '<button class="q" type="button" aria-expanded="false" aria-controls="' . $name . '">' . $name . '</button>' . ('' === $wrapper ? '' : "</$wrapper>") . '<div id="' . $name . '" class="panel" hidden><p>Body</p></div></div>';
    $html = '<style>' . $style . '</style><main><div class="accordion">' . $item('One') . $item('Two') . '</div></main>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $markup = (string) $result['serialized_blocks'];
    $css = implode("\n", array_column($result['assets'], 'content'));
    $rule = static fn (string $target): string => 1 === preg_match('/\.blocks-engine-accordion-toggle-[a-f0-9]+' . preg_quote($target, '/') . '\{([^}]*)\}/', $css, $found) ? $found[1] : '';
    $toggle = '>.wp-block-accordion-heading__toggle';
    $check = static function (bool $condition, string $message) use ($case, $css): void {
        if (!$condition) throw new RuntimeException($case . ': ' . $message . "\n" . $css);
    };
    $check(2 === substr_count($markup, '<!-- wp:accordion-heading '), 'both rows are accordion headings');
    if (null === $closed) {
        $check(2 === substr_count($markup, 'toggle-icon" aria-hidden="true">+</span>') && !str_contains($markup, '"showIcon":false'), 'core keeps its icon');
        $check('' === $rule($toggle . '::after') && '' === $rule($toggle . '[aria-expanded="true"]::after'), 'the toggle restates no generated box');
        continue;
    }
    $check(!str_contains($markup, 'toggle-icon') && str_contains($markup, '<!-- wp:accordion {"className":"accordion","showIcon":false}'), 'core saves no `+`');
    foreach (explode(';', $closed) as $declaration) {
        $check(str_contains(';' . $rule($toggle . '::after') . ';', ';' . $declaration . ';'), 'closed indicator restates ' . $declaration);
    }
    $check($row[3] === $rule($toggle . '[aria-expanded="true"]::after'), 'open indicator restates only what changes');
    foreach ($row[4] as $declaration) {
        $check(str_contains(';' . $rule($toggle) . ';', ';' . $declaration . ';'), 'toggle states ' . $declaration);
    }
    $check(($row[5] ?? '') === $rule($toggle . '::before'), 'only an indicator box is restated before the label');
    if ('' !== $wrapper) {
        $check('position:relative' === $rule('') && 'content:none' === $rule('::after'), 'the heading places the indicator and does not draw it twice');
    }
}

echo "accordion painted indicator ok\n";
