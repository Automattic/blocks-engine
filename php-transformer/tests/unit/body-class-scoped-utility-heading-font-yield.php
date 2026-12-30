<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A builder scopes every utility under a class on <body> (`.x .serif`). The
// heading face is owned by the Global Styles heading element, so on headings
// the scoped utility must yield it like the unscoped `.serif` does.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$compile = static function (string $scope) {
    $s = '' === $scope ? '' : $scope . ' ';
    $css = ('' === $scope ? 'body' : $scope) . '{font-family:"Source Sans Pro",arial,sans-serif;color:#1b1b1b}'
        . $s . '.serif{font-family:"Playfair Display",Georgia,serif}' . $s . '.big{font-size:48px}';
    $html = '<!doctype html><html><head><title>Home</title><style>' . $css . '</style></head><body' . ('' === $scope ? '' : ' class="' . substr($scope, 1) . '"') . '>'
        . '<main><h1 class="serif big">Sky High Safety First</h1><p>Body copy.</p><p><span class="serif">A serif aside.</span></p></main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
    $theme = null;
    foreach ($plan['writes'] as $write) if ('theme.json' === ($write['target_path'] ?? '')) $theme = json_decode($write['payload']['data'], true);
    return array($theme, implode("\n", array_column($plan['assets'], 'content')));
};
foreach (array('' => '.serif', '.x' => '.x .serif') as $scope => $arm) {
    [$theme, $styles] = $compile($scope);
    $assert('var:preset|font-family|heading' === ($theme['styles']['elements']['heading']['typography']['fontFamily'] ?? null), 'Global Styles owns the heading face (' . $arm . ')');
    $rule = implode("\n", array_filter(explode('}', $styles), static fn(string $r): bool => str_contains($r, $arm) && str_contains($r, 'font-family')));
    $assert(1 === preg_match('/' . preg_quote($arm, '/') . '(?::not\((?:[^(){}]|\([^(){}]*\))*\))*:not\(:where\(h1,h2,h3,h4,h5,h6\)\)/', $rule), 'The ' . $arm . ' utility yields its family on headings to the heading element: ' . $rule);
}
echo "Body-class-scoped utility heading font yield passed\n";
