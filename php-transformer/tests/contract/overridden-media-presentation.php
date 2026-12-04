<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// #7844: a media rule overridden by a later unconditional rule can never win,
// so the summary's support CSS must not restate it; without the override it must.
$override = '.contact strong,.faq summary{font-size:16px}';
$css = '.faq summary{font-size:16px;line-height:1.5;list-style:none}@media (max-width:900px){.faq summary{font-size:14px}}' . $override;
$row = '<details><summary>Question one?</summary><p>Answer one.</p></details>';
$carriers = array(
    'accordion' => array($row . str_replace('one', 'two', $row), '\.wp-block-accordion-heading\.blocks-engine-accordion-toggle-[a-f0-9]+>\.wp-block-accordion-heading__toggle'),
    'details' => array($row, '\.wp-block-details\.blocks-engine-disclosure-summary-[a-f0-9]+>summary'),
);
foreach ($carriers as $carrier => [$rows, $selector]) {
    foreach (array('overridden' => false, 'control' => true) as $case => $media) {
        $html = '<!doctype html><html><head><style>' . ($media ? str_replace($override, '', $css) : $css) . '</style></head><body><div class="faq">' . $rows . '</div><p class="contact"><strong>Call us</strong></p></body></html>';
        $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
        $support = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $result['assets'] ?? array()));
        if (1 !== preg_match('/\n' . $selector . '\{([^}]+)\}/', $support, $rule) || 1 !== preg_match('/font-size:(16px|var\(--wp--preset--font-size--[a-z0-9-]+(,16px)?\))/', $rule[1])) {
            throw new RuntimeException($carrier . ' ' . $case . ': the summary keeps its 16px base font-size');
        }
        if ($media !== (1 === preg_match('/@media \(max-width:900px\)\{' . $selector . '\{font-size:14px\}\}/', $support))) {
            throw new RuntimeException($carrier . ' ' . $case . ': the 900px font-size must ' . ($media ? '' : 'not ') . 'be restated');
        }
    }
}
echo "Overridden media presentation contract passed\n";
