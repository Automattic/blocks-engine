<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

/**
 * Whether authored class, id or rel tokens name a brand link (`brand`, `logo`,
 * `site-title`). Pass token attributes only, never prose like `aria-label`:
 * "Brand new products" is not a brand link. `rel="home"` is not in the
 * vocabulary; a caller that treats it as home checks it itself.
 */
final class BrandToken
{
    public static function names(string ...$tokens): bool
    {
        return (bool) preg_match('/(?:^|[^a-z0-9])(?:brand|branding|logo|site-title|site-name|home-link|home-logo)(?:[^a-z0-9]|$)/', strtolower(implode(' ', $tokens)));
    }
}
