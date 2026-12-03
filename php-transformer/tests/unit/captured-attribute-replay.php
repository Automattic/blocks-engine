<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\ViewportEntranceRuntime;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CapturedChoiceGroupScript;

$process = proc_open(array('node', __DIR__ . '/captured-attribute-replay.mjs'), array(0 => array('pipe', 'r'), 1 => STDOUT, 2 => STDERR), $pipes);
if (!is_resource($process)) {
    throw new RuntimeException('Could not start the attribute replay test runner.');
}
fwrite($pipes[0], json_encode(array(ViewportEntranceRuntime::script(), CapturedChoiceGroupScript::viewScript(), CaptureEvidence::VIEWPORT_ENTRANCE), JSON_THROW_ON_ERROR));
fclose($pipes[0]);
exit(proc_close($process));
