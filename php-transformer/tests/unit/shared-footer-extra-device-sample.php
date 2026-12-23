<?php
declare(strict_types=1);

/**
 * A device sample replaces the element's whole style on that device; a device
 * without one keeps the element's own style. One route's capture can sample a
 * device the other routes did not. When that sample repeats the element's own
 * style the footer renders the same on every route and is one footer. A sample
 * that changes the rendering keeps the route's footer apart.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$own = 'font-size:25px;line-height:normal;text-align:center';
$phone = 'font-size:19px;line-height:normal;text-align:center';
$page = static function (string $title, array $samples) use ($own): string {
    $evidence = array() === $samples ? '' : ' data-blocks-engine-capture-device-inline="' . htmlspecialchars((string) json_encode($samples), ENT_QUOTES) . '"';
    return '<!doctype html><html><head><title>' . $title . '</title></head><body>'
        . '<header><nav><a href="/">Home</a><a href="/about/">About</a><a href="/contact/">Contact</a><a href="/work/">Work</a></nav></header>'
        . '<main><h1>' . $title . '</h1><p>Body text for ' . $title . '.</p></main>'
        . '<footer><h2' . $evidence . ' style="' . $own . '">Example Studio</h2></footer></body></html>';
};
/** @return list<list<string>> The routes each footer part serves. */
$footerRoutes = static function (array $samples, array $workSamples) use ($page): array {
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => $page('Welcome', $samples),
        'about/index.html' => $page('About', $samples),
        'contact/index.html' => $page('Contact', $samples),
        'work/index.html' => $page('Work', $workSamples),
    )))->toArray()['source_reports']['wordpress_site_plan'];
    $routes = array();
    foreach ($plan['template_parts'] as $part) {
        if ('footer' !== ($part['area'] ?? null)) continue;
        $paths = $part['placement']['source_paths'] ?? array_keys($part['provenance']['sources'] ?? array());
        sort($paths);
        $routes[] = $paths;
    }
    sort($routes);
    return $routes;
};

$shared = array(array('about/index.html', 'contact/index.html', 'index.html', 'work/index.html'));
$split = array(array('work/index.html'), array('about/index.html', 'contact/index.html', 'index.html'));
$cases = array(
    'no extra sample' => array(array('mobile' => $phone), array('mobile' => $phone), $shared),
    'an extra sample repeating the own style' => array(array('mobile' => $phone), array('mobile' => $phone, 'tablet' => $own), $shared),
    'a repeating sample the browser reserialized' => array(array('mobile' => $phone), array('mobile' => $phone, 'tablet' => 'text-align: center; font-size: 25px; line-height: normal;'), $shared),
    'a repeating sample as the only evidence' => array(array(), array('tablet' => $own), $shared),
    'an extra sample with another size' => array(array('mobile' => $phone), array('mobile' => $phone, 'tablet' => 'font-size:22px;line-height:normal;text-align:center'), $split),
    'an extra sample without one of the own declarations' => array(array('mobile' => $phone), array('mobile' => $phone, 'tablet' => 'font-size:25px;line-height:normal'), $split),
    'an extra sample repeating another device, not the own style' => array(array('mobile' => $phone), array('mobile' => $phone, 'tablet' => $phone), $split),
    'a sample that clears the own style' => array(array('mobile' => $phone), array('mobile' => $phone, 'tablet' => ''), $split),
    'a shared device sampled with another size' => array(array('mobile' => $phone), array('mobile' => 'font-size:17px;line-height:normal;text-align:center'), $split),
    'a shared device repeating the own style on one route only' => array(array('mobile' => $phone), array('mobile' => $own), $split),
);
$failures = array();
foreach ($cases as $name => [$samples, $workSamples, $expected]) {
    $actual = $footerRoutes($samples, $workSamples);
    if ($expected !== $actual) $failures[] = $name . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual);
}
if (array() !== $failures) throw new RuntimeException(implode("\n", $failures));

echo "Shared footer extra device sample: passed\n";
