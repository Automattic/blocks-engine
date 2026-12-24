<?php
declare(strict_types=1);

/**
 * A header or footer that carries a capture device tag is its own box: the
 * site plan writes the element once, in a shared part or in page content, as
 * it writes the same landmark without the tag, plus the device visibility.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$tag = static fn(string $variant): string => " data-blocks-engine-capture-device-{$variant}=\"mobile\"";
$inner = static fn(string $label): string => "<p>{$label}</p><nav><a href=\"/\">Home</a><a href=\"/about/\">About</a></nav>";
// The markup of every part and page that holds the landmark.
$render = static function (string $area, string $chrome, bool $shared): array {
    $files = array();
    foreach (array('index.html' => 'Home', 'about/index.html' => 'About') as $path => $title) {
        $main = "<main><h1>{$title}</h1><p>Text of {$title}</p></main>";
        $own = $shared || 'about/index.html' === $path ? $chrome : '';
        $files[$path] = "<!doctype html><html><head><title>{$title}</title><style>.bar{padding:20px;background:#eee}</style></head><body>" . ('header' === $area ? $own . $main : $main . $own) . '</body></html>';
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    $holding = static fn(array $documents): array => array_values(array_filter(array_column($documents, 'canonical_block_markup'), static fn(string $markup): bool => str_contains($markup, "<{$area}")));
    return array('parts' => $holding($plan['template_parts']), 'pages' => $holding($plan['pages']));
};
$landmark = static fn(string $markup, string $area): string => 1 === preg_match('~<!-- wp:group \{(?:(?!-->).)*"tagName":"' . $area . '".*</' . $area . '><!-- /wp:group -->~s', $markup, $match) ? $match[0] : '';

$viewports = array('hide' => array('mobile' => false), 'only' => array('tablet' => false, 'desktop' => false));
$failures = array();
foreach (array('header', 'footer') as $area) {
    foreach (array('shared by two routes' => true, 'present on one route' => false) as $where => $shared) {
        $box = static fn(string $attributes, string $label = 'Brand'): string => "<{$area} class=\"bar\" style=\"margin-top:3px\"{$attributes}>{$inner($label)}</{$area}>";
        $plain = $landmark($render($area, $box(''), $shared)['parts'][0] ?? '', $area);
        // Name => [chrome, expected landmark tags per document, viewport visibility of a lone tagged landmark].
        $rows = array(
            'hide' => array($box($tag('hide')), 1, $viewports['hide']),
            'only' => array($box($tag('only')), 1, $viewports['only']),
            'tagged div around the landmark' => array("<div{$tag('hide')}>{$box('')}</div>", 1, null),
            'two device copies' => array($box($tag('hide'), 'Wide') . $box($tag('only'), 'Narrow'), 2, null),
        );
        foreach ($rows as $name => [$chrome, $expected, $viewport]) {
            $label = "{$area}, {$name}, {$where}";
            ['parts' => $parts, 'pages' => $pages] = $render($area, $chrome, $shared);
            $documents = array_merge($parts, $pages);
            if (array() === $documents) $failures[] = "{$label}: the landmark is missing.";
            if ($shared && (1 !== count($parts) || array() !== $pages)) $failures[] = "{$label}: expected one shared part and no page copy.";
            foreach ($documents as $markup) {
                $count = substr_count($markup, "<{$area}");
                if ($expected !== $count) $failures[] = "{$label}: {$count} {$area} tags, expected {$expected}.";
                if (null === $viewport) continue;
                $visibility = ',"blockVisibility":' . json_encode(array('viewport' => $viewport));
                $own = $landmark($markup, $area);
                if (1 !== substr_count($own, $visibility)) $failures[] = "{$label}: the device visibility is not carried once.";
                if ('' === $plain || $plain !== str_replace($visibility, '', $own)) $failures[] = "{$label}: classes, style or inner blocks differ from the untagged {$area}.\n  {$plain}\n  {$own}";
            }
        }
    }
}

if (array() !== $failures) {
    fwrite(STDERR, "Device tagged landmark contract failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "Device tagged landmarks are written once.\n";
