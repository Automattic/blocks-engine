<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Tests\Support;

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DeviceDocumentGroups;

/**
 * A captured device document (or a shared part's device copy) is a core/group
 * whose gate rides in runtime attribute metadata. The theme's render filter
 * and the editor module both restate that gate on the group's element. Tests
 * that read a gate from markup render it the same way first.
 */
final class DeviceGateRender
{
    public static function markup(string $markup): string
    {
        return (string) preg_replace_callback('/(<!-- wp:group (\{(?:(?!-->).)*\}) -->\s*<div)\b/', static function (array $match): string {
            $attributes = json_decode($match[2], true);
            $runtime = is_array($attributes) ? ($attributes['metadata']['blocksEngineRuntimeAttributes'] ?? array()) : array();
            $gate = is_array($runtime) ? array_intersect_key($runtime, array_flip(DeviceDocumentGroups::GATE_ATTRIBUTES)) : array();
            $rendered = '';
            foreach ($gate as $name => $value) $rendered .= ' ' . $name . '="' . htmlspecialchars((string) $value, ENT_QUOTES) . '"';
            return $match[1] . $rendered;
        }, $markup);
    }
}
