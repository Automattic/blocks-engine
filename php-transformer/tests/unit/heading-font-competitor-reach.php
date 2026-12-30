<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A section rule that repeats the heading font must yield it, or a new heading
// font in Global Styles never shows on those headings. Only a font rule that can
// reach a heading keeps it there: not an icon font set through the class
// attribute, a reset for form controls, or a class no element has.
$sectionRule = static function (string $rules, string $headingClass): string {
    $css = 'body{font-family:Lora,serif}h1,h2,h3{font-family:Karla,sans-serif}'
        . '.section>.heading h3{font-family:Karla,sans-serif;font-weight:600}' . $rules;
    $html = '<!doctype html><html><head><title>Parts</title><style>' . $css . '</style></head><body><main>'
        . '<div class="section"><div class="heading"><h3' . $headingClass . '>First part</h3></div><p>By far the best <i class="icon-share"></i> part</p></div>'
        . '<div class="section"><div class="heading"><h3>Second part</h3></div></div><form><input name="q"><button>Send</button></form></main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
    $styles = implode("\n", array_column($plan['assets'], 'content'));
    if (1 !== preg_match('/\.section>\.heading h3\{([^}]*)\}/', $styles, $rule)) throw new RuntimeException('The section rule is kept: ' . $styles);
    return $rule[1];
};
foreach (array(
    array('[class^="icon-"]{font-family:Glyphs}', '', false),
    array('[class^="icon-"],[class*=" icon-"]{font-family:Glyphs}', '', false),
    array('.section input,.section button{font-family:Verdana}', '', false),
    // The pruner keeps this rule because the text has the word "far".
    array('.far{font-family:Glyphs}', '', false),
    array('[class^="icon-"]{font-family:Glyphs}', ' class="icon-share"', true),
    array('[class*=icon]{font-family:Glyphs}', ' class="big-icon"', true),
    array('[class*="big part"]{font-family:Glyphs}', ' class="big part"', true),
    array(':is(input,h3){font-family:Glyphs}', '', true),
) as [$rules, $headingClass, $keeps]) {
    $rule = $sectionRule($rules, $headingClass);
    if ($keeps !== str_contains($rule, 'font-family')) throw new RuntimeException("$rules beside <h3$headingClass>: the section rule must " . ($keeps ? 'keep' : 'yield') . ' its font: ' . $rule);
}
echo "Heading font competitor reach passed\n";
