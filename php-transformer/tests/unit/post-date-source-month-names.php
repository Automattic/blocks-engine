<?php
declare(strict_types=1);

// WordPress abbreviates months its own way: French "Jan" and "Fév" where a
// page writes "janv." and "févr.". A post date that became dynamic must still
// read as the source wrote it, and a month no post names keeps WordPress's.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n"); ++$failures; }
};
$post = static fn(string $title, string $published, string $date): string => '<!DOCTYPE html><html lang="fr"><head><title>' . $title . '</title><meta property="article:published_time" content="' . $published . '"><script type="application/ld+json">{"@type":"BlogPosting","headline":"' . $title . '","datePublished":"' . $published . '"}</script></head><body><article><p><span>' . $date . '</span></p><h1>' . $title . '</h1><p>Un texte sur ' . $title . '.</p></article></body></html>';
$source = static function (array $posts) use ($post): array {
    $files = array('index.html' => '<!DOCTYPE html><html lang="fr"><head><title>Accueil</title></head><body><main><h1>Accueil</h1><p>Bienvenue.</p></main></body></html>');
    foreach ($posts as $slug => [$published, $date]) $files["post/{$slug}/index.html"] = $post('Article ' . $slug, $published, $date);
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
    $plan = (new WordPressSitePlan())->fromCompilerResult($plan);
    return array($plan, (string) (array_column($plan['writes'], 'payload', 'target_path')['functions.php']['data'] ?? ''));
};

class WP_Locale
{
    public array $month = array();
    public array $month_abbrev = array();
}
function is_admin(): bool { return false; }
function zeroise(int|string $number, int $threshold): string { return sprintf('%0' . $threshold . 's', $number); }
function add_action(string $hook, callable $callback): void { $callback(); }

/** WordPress's abbreviated month names after the theme's own month filter ran. */
$abbreviations = static function (string $functions, array $months): array {
    $GLOBALS['wp_locale'] = new WP_Locale();
    foreach ($months as $number => [$name, $abbreviation]) {
        $GLOBALS['wp_locale']->month[$number] = $name;
        $GLOBALS['wp_locale']->month_abbrev[$name] = $abbreviation;
    }
    if (preg_match('/^add_action\( \'init\', static function \(\): void \{\n    global \$wp_locale;.*?^\} \);$/ms', $functions, $match)) eval($match[0]);
    return array_values($GLOBALS['wp_locale']->month_abbrev);
};
$french = array('01' => array('janvier', 'Jan'), '02' => array('février', 'Fév'), '10' => array('octobre', 'Oct'), '12' => array('décembre', 'Déc'));

[$plan, $functions] = $source(array('un' => array('2026-01-28T13:44:01Z', '28 janv.'), 'deux' => array('2026-02-04T09:13:20Z', '4 févr.'), 'trois' => array('2025-12-03T09:13:20Z', '3 déc. 2025')));
$assert('' !== $functions, 'the plan writes functions.php');
$assert(str_contains(implode('', array_column($plan['templates'], 'canonical_block_markup')), '"format":"j M."'), 'a yearless post date is dynamic');
$assert(array('janv', 'févr', 'Oct', 'déc') === $abbreviations($functions, $french), 'dates print the months as the source wrote them, others as WordPress does');
$assert(array('Jan', 'Feb') === $abbreviations($functions, array('01' => array('January', 'Jan'), '02' => array('February', 'Feb'))), 'an owner who changes the site language gets its month names');

[, $functions] = $source(array('un' => array('2026-01-28T13:44:01Z', 'Jan 28, 2026'), 'deux' => array('2026-02-04T09:13:20Z', 'Feb 4, 2026')));
$assert(!str_contains($functions, 'month_abbrev'), 'names WordPress already prints add nothing to the theme');

if ($failures > 0) exit(1);
echo "Post date source month names passed.\n";
