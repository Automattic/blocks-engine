<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

// The root font set through the `font` shorthand is the same Global Styles
// default as a `font-family` longhand: theme.json states it as
// styles.typography.fontFamily, so the body rule must yield the family or a
// Global Styles font edit never reaches the page.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$compile = static function (string $html): array {
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
    $theme = array();
    foreach ($plan['writes'] as $write) {
        if ('theme.json' === $write['target_path']) $theme = json_decode($write['payload']['data'], true);
    }
    $rules = array();
    foreach ($plan['assets'] as $asset) {
        (new CssStylesheetTransformer())->visitStyleRules((string) ($asset['content'] ?? ''), static function (string $selector, string $body, array $ancestors) use (&$rules): void {
            if (array() !== $ancestors) return;
            foreach (CssRuleAnalyzer::declarationList($body) as $declaration) $rules[trim($selector)][$declaration['name']] = $declaration['value'];
        });
    }
    return array($theme, $rules);
};
$source = (string) file_get_contents(dirname(__DIR__) . '/fixtures/body-font-shorthand-global-styles.html');
[$theme, $rules] = $compile($source);
$assert('var:preset|font-family|body' === ($theme['styles']['typography']['fontFamily'] ?? null), 'The body shorthand family is the root Global Styles font');
foreach (array('body', ':root body.editor-styles-wrapper') as $selector) {
    $body = $rules[$selector] ?? array();
    $assert(!isset($body['font']) && !isset($body['font-family']), $selector . ' must yield its shorthand family to Global Styles: ' . json_encode($body));
    // The shorthand's other longhands keep rendering as authored.
    $assert('500' === ($body['font-weight'] ?? null) && '1.68' === ($body['line-height'] ?? null) && str_contains($body['font-size'] ?? '', '1rem'), $selector . ' keeps the shorthand size, weight and line height: ' . json_encode($body));
}
$assert('antialiased' === ($rules['body']['-webkit-font-smoothing'] ?? null), 'Unrelated body declarations stay');
// A component's own shorthand is not a Global Styles default and stays whole.
[, $componentRules] = $compile(str_replace('h1{font-family:var(--serif)}', 'h1{font-family:var(--serif)}.note{font:italic 700 .9rem/1.2 var(--serif)}', str_replace('<p>', '<p class="note">', $source)));
$assert(str_contains($componentRules['.note']['font'] ?? '', 'italic 700'), 'A component font shorthand stays source-owned: ' . json_encode($componentRules['.note'] ?? null));
// The last of several equal body rules owns the root font (#2523).
[$theme] = $compile('<html><head><title>Quotes</title><style>html{font-family:sans-serif}body{font-family:Georgia,serif}</style><style>body{font-family:Verdana,sans-serif}</style></head><body><main><h1>Quotes</h1><p>Text.</p></main></body></html>');
$families = array_column($theme['settings']['typography']['fontFamilies'] ?? array(), 'fontFamily', 'slug');
$assert('var:preset|font-family|body' === ($theme['styles']['typography']['fontFamily'] ?? null) && 'Verdana,sans-serif' === ($families['body'] ?? null), 'The later body rule is the root font: ' . json_encode($families));
echo "Body font shorthand yields to Global Styles passed\n";
