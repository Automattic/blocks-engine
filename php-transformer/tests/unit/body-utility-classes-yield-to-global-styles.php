<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

// A source that styles its root through utility classes on <body> keeps
// those classes on the WordPress body. Their rules outrank Global Styles'
// `body` rule, so when they restate the root colours and font theme.json
// already states, a Global Styles edit never reaches the page. On the body
// they must yield; on any other element wearing the class they still apply.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => (string) file_get_contents(dirname(__DIR__) . '/fixtures/body-utility-class-global-styles.html'))))->toArray()['source_reports']['wordpress_site_plan'];
$theme = array();
foreach ($plan['writes'] as $write) {
    if ('theme.json' === $write['target_path']) $theme = json_decode($write['payload']['data'], true);
}
$styles = $theme['styles'] ?? array();
$assert('var:preset|color|base' === ($styles['color']['background'] ?? null) && 'var:preset|color|contrast' === ($styles['color']['text'] ?? null) && 'var:preset|font-family|body' === ($styles['typography']['fontFamily'] ?? null), 'The body classes state the root Global Styles: ' . json_encode($styles));
// Each class's rules, as [selector, declarations] pairs, across every stylesheet.
$rules = array();
foreach ($plan['assets'] as $asset) {
    (new CssStylesheetTransformer())->visitStyleRules((string) ($asset['content'] ?? ''), static function (string $selector, string $body, array $ancestors) use (&$rules): void {
        if (array() !== $ancestors) return;
        foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array($selector) as $arm) {
            if (!preg_match('/\.(bg-paper|text-ink|font-sans|antialiased)(?![\w-])/', $arm, $class)) continue;
            $declarations = array();
            foreach (CssRuleAnalyzer::declarationList($body) as $declaration) $declarations[$declaration['name']] = $declaration['value'];
            $rules[$class[1]][] = array(trim($arm), $declarations);
        }
    });
}
$reachesBody = static fn(string $selector): bool => !str_contains($selector, ':not(:where(body))');
foreach (array('bg-paper' => 'background-color', 'text-ink' => 'color', 'font-sans' => 'font-family') as $class => $property) {
    $kept = array_filter($rules[$class] ?? array(), static fn(array $rule): bool => isset($rule[1][$property]));
    $assert(array() !== $kept, ".$class keeps its $property for other elements wearing it");
    foreach ($kept as [$selector, $declarations]) $assert(!$reachesBody($selector), ".$class must leave the root $property to Global Styles on the body: $selector " . json_encode($declarations));
}
$assert((bool) array_filter($rules['antialiased'] ?? array(), static fn(array $rule): bool => $reachesBody($rule[0]) && isset($rule[1]['-webkit-font-smoothing'])), 'A body class declaration Global Styles does not state stays on the body');
echo "Body utility classes yield to Global Styles passed\n";
