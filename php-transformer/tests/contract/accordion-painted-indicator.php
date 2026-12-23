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

echo "accordion painted indicator ok\n";
