<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

// A body utility class can read a custom property its own rule sets
// (`.bg-paper{--bg-alpha:1;background-color:rgba(243,244,246,var(--bg-alpha))}`,
// as utility frameworks write opacity). The colour still restates the root
// Global Styles colour, so on the body it must yield like a plain one does
// (body-utility-classes-yield-to-global-styles.php). Other elements wearing
// the class keep the colour, bound to its preset.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => (string) file_get_contents(dirname(__DIR__) . '/fixtures/body-utility-class-own-custom-property.html'))))->toArray()['source_reports']['wordpress_site_plan'];
$theme = array();
foreach ($plan['writes'] as $write) {
    if ('theme.json' === $write['target_path']) $theme = json_decode($write['payload']['data'], true);
}
$styles = $theme['styles'] ?? array();
$assert('var:preset|color|base' === ($styles['color']['background'] ?? null) && 'var:preset|color|contrast' === ($styles['color']['text'] ?? null), 'The body classes state the root Global Styles colours: ' . json_encode($styles));
$rules = array();
foreach ($plan['assets'] as $asset) {
    (new CssStylesheetTransformer())->visitStyleRules((string) ($asset['content'] ?? ''), static function (string $selector, string $body, array $ancestors) use (&$rules): void {
        if (array() !== $ancestors) return;
        foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array($selector) as $arm) {
            if (!preg_match('/\.(bg-paper|text-ink)(?![\w-])/', $arm, $class)) continue;
            $declarations = array();
            foreach (CssRuleAnalyzer::declarationList($body) as $declaration) $declarations[$declaration['name']] = $declaration['value'];
            $rules[$class[1]][] = array(trim($arm), $declarations);
        }
    });
}
foreach (array('bg-paper' => 'background-color', 'text-ink' => 'color') as $class => $property) {
    $kept = array_filter($rules[$class] ?? array(), static fn(array $rule): bool => isset($rule[1][$property]));
    $assert(array() !== $kept, ".$class keeps its $property for other elements wearing it");
    foreach ($kept as [$selector, $declarations]) $assert(str_contains($selector, ':not(:where(body))'), ".$class must leave the root $property to Global Styles on the body: $selector " . json_encode($declarations));
}
$section = array_filter($rules['bg-paper'], static fn(array $rule): bool => str_starts_with($rule[1]['background-color'] ?? '', 'var(--wp--preset--color--base,'));
$assert(array() !== $section, 'The section wearing .bg-paper keeps its colour bound to the base preset: ' . json_encode($rules['bg-paper']));
echo "Body utility class with its own custom property yields to Global Styles passed\n";
