<?php
/**
 * Applies CI's PHP error settings to test processes.
 */

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Tests\Support;

final class TestPhpIni
{
    public static function configure(): void
    {
        error_reporting(E_ALL);
        ini_set('display_errors', 'On');

        $scanDir = getenv('PHP_INI_SCAN_DIR');
        $testsIni = dirname(__DIR__) . '/ini';
        $suffix = PATH_SEPARATOR . $testsIni;
        if ( false === $scanDir || ( $scanDir !== $testsIni && !str_ends_with($scanDir, $suffix) ) ) {
            // An empty first entry keeps the compiled scan dir when unset.
            // An explicitly empty value disables the host's additional ini files.
            putenv('PHP_INI_SCAN_DIR=' . ('' === $scanDir ? $testsIni : $scanDir . $suffix));
        }
    }
}
