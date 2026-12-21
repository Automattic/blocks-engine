<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticStyleParityRunner;

function add_filter(string $name, callable $callback, int $priority, int $arguments): void
{
    $GLOBALS['navigationSpacingFilters'][$name] = $callback;
}

$reduction = <<<'HTML'
<style>.tabs{text-align:center}.tabs ul{list-style:none;margin:0;padding:0}.tabs li{display:inline-block}.tabs a{display:block;padding:8px 12px}</style>
<nav class="tabs"><ul><li><a href="/">Home</a></li>
<li><a href="/about">About</a></li>
<li><a href="/contact">Contact us</a></li></ul></nav>
HTML;
// Like the captured header: an explicit block landmark contains a widget
// whose inherited centering reaches a nested list. Keep a hidden item and
// the asymmetric whitespace around it to exercise the visible boundary.
$wrapped = <<<'HTML'
<style>
article,aside,header,nav,section{display:block}
.menu-widget{text-align:center;font:16px Arial,sans-serif}
@media(max-width:500px){.menu-widget{font-size:20px}}
ul.tabs{list-style:none;margin:0;padding:0}
.tabs li{display:inline-block;margin:0 8px;vertical-align:top}
.tabs li a{display:inline-block;padding:8px 12px;font-size:15px}
.tabs .overflow-control{display:none}
</style>
<header><nav><div class="menu-widget"><div class="menu-content"><ul class="tabs">
<li><a href="/">Home</a></li>
<li><a href="/about">About</a></li>
<li class="overflow-control"><a href="/more">More</a></li><li><a href="/contact">Contact us</a></li><li><a href="/privacy">Privacy policy</a></li>
</ul></div></div></nav></header>
HTML;

$pages = array();
$contractFailures = array();
$coreCss = file_get_contents(dirname(__DIR__) . '/fixtures/core-navigation-style.css');
foreach (array('reduction' => $reduction, 'wrapped' => $wrapped) as $shape => $fixture) {
    $source = '<!doctype html><meta charset="utf-8">' . $fixture;
    $compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $source)))->toArray();
    $markup = $compiled['serialized_blocks'];
    if (!preg_match('/<!-- wp:navigation (\{.*?\}) -->/', $markup, $nav)) {
        throw new RuntimeException('Expected an editable navigation for ' . $shape);
    }
    $attrs = json_decode($nav[1], true, 512, JSON_THROW_ON_ERROR);
    if ('wrapped' === $shape && 'default' !== ($attrs['layout']['type'] ?? null)) {
        throw new RuntimeException('The wrapped list must exercise the default navigation layout.');
    }

    // Exercise the emitted render filter with a minimal WordPress hook stub.
    // The fidelity renderer supplies Core's stable nav/list/link markup.
    $GLOBALS['navigationSpacingFilters'] = array();
    $plan = $compiled['source_reports']['wordpress_site_plan'];
    foreach ($plan['writes'] as $write) {
        if ($write['target_path'] !== $plan['theme']['bootstrap']) continue;
        $payload = $write['payload'];
        $php = 'base64' === $payload['encoding'] ? base64_decode($payload['data'], true) : $payload['data'];
        if (preg_match('/^\$blocks_engine_navigation_item_space = .*?^unset\( \$blocks_engine_navigation_item_space \);/ms', $php, $filter)) {
            eval($filter[0]);
        }
    }
    $renderItem = $GLOBALS['navigationSpacingFilters']['render_block_core/navigation-link'] ?? null;
    if (null === $renderItem) {
        $contractFailures[] = $shape . ': missing navigation item whitespace hook';
    }
    $native = StaticStyleParityRunner::candidateHtmlFromSerializedBlocks($markup);
    $native = preg_replace_callback('/<li class="wp-block-navigation-item ([^"]*)">.*?<\/li>/s', static function (array $item) use ($renderItem): string {
        $html = str_replace('class="wp-block-navigation-item ', 'class="wp-block-navigation-item wp-block-navigation-link ', $item[0]);
        return null === $renderItem ? $html : $renderItem($html, array('attrs' => array('className' => $item[1])));
    }, $native);
    $styles = '';
    foreach ($compiled['assets'] as $asset) {
        if ('css' !== $asset['kind'] || 'editor' === ($asset['stylesheet_target'] ?? '')) continue;
        $media = htmlspecialchars($asset['media'] ?? '', ENT_QUOTES);
        $styles .= '<style media="' . $media . '">' . $asset['content'] . '</style>';
    }
    // Core's layout support supplies flex in the original reduction only.
    $layout = 'default' === ($attrs['layout']['type'] ?? '') ? 'display:block' : 'display:flex;flex-wrap:wrap';
    if ('center' === ($attrs['layout']['justifyContent'] ?? '')) $layout .= ';justify-content:center';
    $pages[$shape] = array($source, '<!doctype html><meta charset="utf-8"><style>' . $coreCss . 'nav.wp-block-navigation{' . $layout . '}</style>' . $styles . $native);
}

$chrome = HeadlessChrome::find();
if ('' !== $chrome) {
    $page = '<!doctype html><meta charset="utf-8">';
    foreach ($pages as $shape => [$source, $imported]) {
        foreach (array(390, 768, 1440) as $width) {
            foreach (array($source, $imported) as $html) {
                $page .= '<iframe width="' . $width . '" height="400" data-shape="' . $shape . '" srcdoc="' . htmlspecialchars($html, ENT_QUOTES) . '"></iframe>';
            }
        }
    }
    $page .= <<<'HTML'
<script>
window.onload = () => {
    const frames = Array.from(document.querySelectorAll('iframe'));
    const read = frame => Array.from(frame.contentDocument.querySelectorAll('nav li'))
        .filter(item => item.getBoundingClientRect().width > 0)
        .map(item => {
            const {x, y, right} = item.getBoundingClientRect();
            return {label: item.textContent.trim(), x, y, right};
        });
    const poll = attempt => {
        const rows = frames.map(read);
        const settled = frames.every((frame, i) => frame.contentWindow.innerWidth === frame.clientWidth
            && rows[i].length === (frame.dataset.shape === 'wrapped' ? 4 : 3));
        if (!settled) {
            if (attempt < 500) setTimeout(() => poll(attempt + 1), 20);
            return;
        }
        const report = document.createElement('pre');
        report.id = 'positions';
        report.textContent = JSON.stringify(rows);
        document.body.append(report);
    };
    poll(0);
};
</script>
HTML;
    $path = tempnam(HeadlessChrome::tempDirectory(), 'inline-nav-');
    try {
        rename($path, $path . '.html');
        $path .= '.html';
        file_put_contents($path, $page);
        $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --hide-scrollbars --timeout=20000 --dump-dom ' . escapeshellarg('file://' . $path) . ' 2>/dev/null');
        if (!preg_match('/<pre id="positions">(.*?)<\/pre>/', $output, $match)) {
            throw new RuntimeException('Missing settled navigation measurements.');
        }
        $rows = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
        $index = 0;
        foreach (array_keys($pages) as $shape) {
            foreach (array(390, 768, 1440) as $width) {
                [$source, $imported] = array_slice($rows, $index, 2);
                $index += 2;
                foreach ($source as $i => $item) {
                    $other = $imported[$i];
                    $gap = $i > 0 && $item['y'] === $source[$i - 1]['y'] ? $item['x'] - $source[$i - 1]['right'] : null;
                    $otherGap = $i > 0 && $other['y'] === $imported[$i - 1]['y'] ? $other['x'] - $imported[$i - 1]['right'] : null;
                    $sameGap = null === $gap || null === $otherGap ? $gap === $otherGap : abs($gap - $otherGap) <= 2;
                    if ($item['label'] !== $other['label'] || abs($item['x'] - $other['x']) > 2 || !$sameGap) {
                        $contractFailures[] = "$shape at {$width}px, {$item['label']}: x {$item['x']} vs {$other['x']}; gap "
                            . ($gap ?? 'line break') . ' vs ' . ($otherGap ?? 'line break');
                    }
                }
            }
        }
    } finally {
        unlink($path);
    }
}
if (array() !== $contractFailures) {
    throw new RuntimeException(implode("\n", $contractFailures));
}
echo "PASS: Inline-flow navigation positions and gaps\n";
