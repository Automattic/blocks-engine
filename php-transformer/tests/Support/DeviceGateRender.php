<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Tests\Support;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DeviceDocumentGroups;

/**
 * A captured device document (or a shared part's device copy) is a core/group
 * whose gate rides in runtime attribute metadata. The theme's render filter
 * and the editor module both restate that gate on the group's element. Tests
 * that read a gate from markup render it the same way first. A folded device
 * variant is a core/group whose device class stands for its capture tag, so
 * that tag is restated too.
 */
final class DeviceGateRender
{
    public static function markup(string $markup): string
    {
        return (string) preg_replace_callback('/(<!-- wp:group (\{(?:(?!-->).)*\}) -->\s*<div)\b/', static function (array $match): string {
            $attributes = json_decode($match[2], true);
            $runtime = is_array($attributes) ? ($attributes['metadata']['blocksEngineRuntimeAttributes'] ?? array()) : array();
            $gate = is_array($runtime) ? array_intersect_key($runtime, array_flip(DeviceDocumentGroups::GATE_ATTRIBUTES)) : array();
            foreach (array(CaptureEvidence::DEVICE_ONLY => EngineMarker::DEVICE_ONLY_CLASS_PREFIX, CaptureEvidence::DEVICE_HIDE => EngineMarker::DEVICE_HIDE_CLASS_PREFIX) as $name => $prefix) {
                if (preg_match('/(?:^|\s)' . preg_quote($prefix, '/') . '(\S+)/', (string) ($attributes['className'] ?? ''), $profile)) $gate[$name] = $profile[1];
            }
            $rendered = '';
            foreach ($gate as $name => $value) $rendered .= ' ' . $name . '="' . htmlspecialchars((string) $value, ENT_QUOTES) . '"';
            return $match[1] . $rendered;
        }, $markup);
    }
}
