# PHP Transformer

> **Read-only package mirror:** the standalone repository [`Automattic/blocks-engine-php-transformer`](https://github.com/Automattic/blocks-engine-php-transformer) is an automated subtree split of the [`Automattic/blocks-engine`](https://github.com/Automattic/blocks-engine) monorepo's `php-transformer/` directory. Development, issues, and pull requests happen in Blocks Engine.

PHP Transformer is a PHP primitive for converting source content and generated website artifacts into WordPress-native block outputs.

This package is intentionally origin-clean: it exposes transformer primitives and result contracts without publishing compatibility wrappers or product adapters for downstream plugins.

This package's canonical identity is `automattic/blocks-engine-php-transformer`, exposed through the `Automattic\BlocksEngine\PhpTransformer\` namespace.

For local WordPress consumers, the same directory can also be installed as a plugin. The plugin bootstrap is intentionally thin: it loads the canonical library and exposes helper functions that return the same result envelopes as the class APIs.

## Library lint contract

`composer lint` runs the repository-owned `phpcs.xml.dist` correctness rules
against the library, WordPress adapter/bootstrap, and owned PHP harnesses.
The rules check PHP syntax, deprecated functions, portable PHP opening tags,
unconditional branches, invalid final modifiers, and useless method overrides.
Dependencies and generated Node installation trees are outside the owned scope.

The package uses its existing four-space, typed, namespaced library conventions.
Its thin WordPress integration does not impose plugin formatting, naming, or
request-security assumptions on the compiler. Homeboy discovers this same
ruleset for release lint; CI runs it on every supported PHP version alongside
`composer test:lint`, which proves that malformed PHP and deprecated calls fail
while valid library code passes. Canonical, parity, package-install, WordPress,
and browser checks remain the behavioral acceptance gates.

`composer lint:types` also runs the repository's PHPStan level-0 symbol and
initialization gate on shipped PHP, using WordPress API stubs for its adapters.
Level 0 establishes the explicit foundational contract: resolvable classes,
members and calls, valid declarations, and initialized readonly collaborators.
PHPDoc is descriptive at untrusted-data boundaries rather than proof that an
input already passed validation. The gate has no baseline or ignored errors.

The owned JavaScript harnesses and bundled scripts in `resources/editor` use
`eslint.config.mjs` for parser, constructor, duplicate declaration/case,
assignment, unreachable-code and `typeof` correctness checks. Run
`npm run lint --prefix tools/visual-parity` to run the same checks as CI.

## Boundary

PHP Transformer owns reusable transformation primitives:

- HTML to parsed WordPress block arrays.
- Markdown, HTML, and blocks conversion with HTML as the canonical interchange contract. Markdown converts directly to and from HTML; block conversions compose across that HTML boundary.
- Generated website artifact normalization.
- Serializable block output, document output, asset manifests, diagnostics, fallbacks, and provenance.
- Generic per-call context and provenance metadata for downstream wrappers.
- Generic conversion report projections for fallback diagnostics, source selectors, asset references, navigation candidates, presentation signals, and metrics.
- WordPress runtime adapters for calls that require WordPress APIs.

PHP Transformer does not own product workflows such as importer admin screens, uploaded ZIP intake, theme activation, Studio-specific orchestration, WordPress.com deployment behavior, or self-improving loop control. Product-specific compatibility wrappers belong in downstream packages, not in the canonical package API.

## Namespace Map

- `HtmlToBlocks` - low-level HTML to core block transforms.
- `FormatBridge` - declared-format normalization and format-to-format conversion.
- `ArtifactCompiler` - generated artifact bundle normalization and compilation.
- `StaticSite` - internal static-site compilation support.
- `WordPress` - runtime adapters around WordPress functions.
- `Contract` - shared result envelopes and diagnostics.

## Public API Surface

Consumers should treat these classes and interface as the public entrypoints for the current package:

- `Contract\TransformerResult` - stable result envelope. Use `toArray()` for complete compatibility boundaries or `toWordPressSitePlanView()` for bounded WordPress materialization handoffs.
- `AssetAnalysis\SrcsetParser` - parses, lists, and rewrites `srcset` candidates while preserving URL-internal commas and descriptors.
- `HtmlToBlocks\HtmlTransformer` - converts supported HTML elements into WordPress block arrays and serialized block markup. Unsupported top-level HTML is reported in `fallbacks`.
- `FormatBridge\FormatBridge` - normalizes and converts declared `html`, `markdown`, and serialized `blocks` content through `convertResult()`, using HTML as the direct interchange contract for Markdown. Markdown support is optional: the adapter registers only when `league/commonmark` + `league/html-to-markdown` are loadable (vendored copies may omit them and `FormatBridge/MarkdownAdapter.php` entirely), otherwise markdown conversion fails cleanly as `unsupported_source_format` and `supportedFormats()` omits `markdown`.
- `FormatBridge\FormatAdapterInterface` - adapter contract for adding formats to `FormatBridge` when a consumer genuinely needs a package-level extension point.
- `FormatBridge\HtmlInterchangeAdapterInterface` - optional adapter capability for direct conversion across the canonical HTML boundary without a lossy block round trip.
- `ArtifactCompiler\ArtifactCompiler` - normalizes generated website artifact bundles into the shared result envelope, including block markup, source reports, assets, components, documents, and block type artifacts.
- `WordPressSitePlan\WordPressSitePlan` - projects an artifact result to the self-contained v2 block-theme plan.
- `WordPressSitePlan\WordPressSitePlanView` - exposes the self-contained WordPress site plan and required ancillary materialization contracts without duplicating legacy compiler projections.
- `WordPressSitePlan\WordPressSitePlanResolver` - resolves that plan's declared asset tokens with an explicit runtime `theme_uri`.
- `WordPress\Runtime` - adapter for WordPress functions used by the transformer when running inside or outside WordPress.

The remaining classes in `src/HtmlToBlocks`, `src/FormatBridge`, and `src/ArtifactCompiler` are implementation details. Concrete bundled adapters, registries, normalizers, and factories may change as the bridge expands.

### Shared HTML Source

Artifact HTML may reference shared fragments with exactly this comment syntax:

```html
<!--#include virtual="/parts/header.html" -->
```

The filename contains one or more ASCII letters, digits, `_` or `-`, followed by
`.html`. Paths are relative to the artifact's website root, including a retained
`website/` prefix when present. Quotes, spaces and keyword case are literal;
nested directories and alternate directive forms are outside this contract.
Fragments may reference other fragments using the same syntax.

Normalization expands actual comment nodes before asset extraction and site-plan
compilation, preserving surrounding bytes. Strings in scripts, styles and
attributes remain literal, as do unrelated comments. Referenced fragments are
shared source resources, not additional pages or duplicate unbound parts.
Missing files, cycles and exceeded compiler budgets reject compilation. Whole,
staged and reference-backed compilation use the same producer-neutral contract.

### Staged Artifact Compilation

`ArtifactCompiler` also supports resumable, source-agnostic artifact preparation when shared resources are reused across page batches. `prepareShared($artifact)` returns a serializable immutable shared plan. `preparePage($artifact, $sharedPlan, $pageId)` returns one independently validated page plan bound to the shared digest, while `preparePages($artifact, $sharedPlan)` creates every equivalent page plan after one whole-artifact partition for efficient fan-out. `compilePage($artifact, $sharedPlan, $pageId)` adds a digest-bound compiled document receipt that can be persisted by a worker; `compilePreparedPages($sharedPlan, $pagePlans)` produces the same independent receipts while reusing bounded shared analysis across batches on the same worker compiler for the same validated shared plan. `compose($sharedPlan, $pagePlans)` verifies every digest, canonicalizes page and file order, and reuses compiled receipts when every supplied page has one; uncompiled plans retain the existing result-envelope behavior.

File ownership is generic artifact metadata: `metadata.compilation` is either `array('scope' => 'shared')` or `array('scope' => 'page', 'id' => '...')`. In its absence, normalized HTML files are page-owned by path and other files are shared. The plan arrays contain their limits, diagnostics, normalized input summaries, payloads, and generic `blocks-engine/php-transformer/source-operation/v1` identity, so callers can serialize them between preparation and composition. Source hashes are path-canonical and composition retains the whole-artifact input-key provenance. `compile()` remains the compatible whole-artifact entrypoint; completed staged receipts skip per-document transformation during final canonical aggregation.

### Canonical Examples

```php
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\FormatBridge\FormatBridge;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanView;

$htmlResult = (new HtmlTransformer())->transform('<h1>Hello</h1>', array(
    'source' => 'fixture:home-html',
    'scope' => 'import-preview',
))->toArray();

$formatResult = (new FormatBridge())->convertResult('# Hello', 'markdown', 'blocks', array(
    'context' => array(
        'strict'          => true,
        'allow_fallbacks' => false,
    ),
))->toArray();

$artifactResult = (new ArtifactCompiler())->compile(array(
    'generated_html' => '<main><h1>Hello</h1></main>',
))->toArray();

$plan = (new WordPressSitePlan())->fromResult($artifactResult);
$planView = (new WordPressSitePlanView())->fromResult($artifactResult);
$resolvedPlan = (new WordPressSitePlanResolver())->resolve($plan, array(
    'theme_uri' => 'https://example.test/wp-content/themes/generated-site',
));
```

### WordPress Plugin Usage

Install or symlink the `php-transformer/` directory into `wp-content/plugins/blocks-engine-php-transformer/`, run `composer install --no-dev` inside the plugin directory when Markdown conversion is needed, and activate **Blocks Engine PHP Transformer**.

The plugin does not register product workflows. It only makes the canonical transformer available to WordPress plugins that want to depend on it before Composer distribution is settled.

```php
$result = blocks_engine_php_transformer_transform_html('<h1>Hello</h1>', array(
    'source' => 'plugin:consumer',
    'scope'  => 'import-preview',
));

$artifact = blocks_engine_php_transformer_compile_artifact(array(
    'generated_html' => '<main><h1>Hello</h1></main>',
));
```

Available plugin helpers:

- `blocks_engine_php_transformer_version()`
- `blocks_engine_php_transformer_path()`
- `blocks_engine_php_transformer_transform_html()`
- `blocks_engine_php_transformer_convert_format()`
- `blocks_engine_php_transformer_compile_artifact()`

### Diagnostics And Unsupported Paths

Public transformation entrypoints return `TransformerResult` wherever a conversion can partially succeed or needs structured diagnostics. Result diagnostics include a stable `code`, human-readable `message`, and `source` class.

### Transformation Options

Public entrypoints accept a generic options array. `source` and `scope` are copied into provenance metadata so wrappers can identify the caller-owned source without making the transformer package depend on that wrapper. The same values can be nested under `provenance`.

`HtmlTransformer`, `FormatBridge::convertResult()` with an `html` source, and `ArtifactCompiler::compileFragment()` with `html` accept `validation_evidence` as `full` (the default) or `compact`; explicit `null` and every other value are rejected. Full preserves the established report envelope. Compact retains validator status and complete findings, but semantic-parity report projections explicitly omit the landmark and navigation-menu inventories with an `evidence.detail`/`evidence.omitted` declaration; its duplicated `conversion_report.semantic_parity` projection matches. Non-HTML `FormatBridge` conversions do not produce these HTML validation reports. `ArtifactCompiler::compile()` has no generic options argument and staged artifact APIs do not expose per-document validation reports, so compact evidence does not apply to full artifact compilation.

`destination_block_supports` lists the core block supports the destination has beyond the engine's baseline, as a map of block name to support names: `array('core/button' => array('ariaLabel'))`. `HtmlTransformer`, `FormatBridge::convertResult()` and `ArtifactCompiler::compileFragment()` take it as an option; `ArtifactCompiler::compile()` and the staged APIs take it as a top-level artifact key and include it in the shared plan's identity. Malformed entries are ignored, and leaving it out keeps the baseline output. With `ariaLabel` on `core/button`, a button-style link whose `aria-label` differs from its visible text becomes a native Button; a link `core/button` cannot hold faithfully stays an `accessible-link` block. Pass it only when the destination registers the support, because older versions treat the saved markup as invalid.

`context.strict` and `context.allow_fallbacks` are normalized into the result `context`. Top-level `strict` and `allow_fallbacks` are also accepted for simple callers. `HtmlTransformer` keeps default fallback behavior unchanged; callers that pass `allow_fallbacks => false` receive `success_with_warnings`, or `failed` when `strict` is also true and unsupported HTML is encountered.

`HtmlTransformer::transform()` treats block-delimited input as HTML by default, and artifact imports always use this default. For trusted block markup only, pass `array('preserve_block_markup' => true)` as the transform options. With that option set, when the input contains block delimiters at element boundaries, it is parsed with `Runtime::parseBlocks()` and every parsed block is kept as written. Only top-level freeform HTML and loose HTML inside a container block (between its wrapper tags, before, between or after its inner blocks) is converted, then spliced into `innerBlocks`/`innerContent` at its position and serialized with `Runtime::serializeBlocks()`. Whitespace and comment-only strings are untouched. The merged result carries every converted fragment's assets, diagnostics, fallbacks and metrics; status is `success` only when every input block survives and every fragment converted cleanly. HTML that cannot be converted stays in the output with a `block_markup_input_html_kept` diagnostic. Delimiters that sit inside HTML elements (block comments pasted into page text) mark an HTML document: it takes the HTML path, and the result reports `block_markup_input_stray_delimiters` instead of `success`. Delimiters that do not pair by name (a block without its closer, a block closed by a closer with another block's name, or an extra closer after an element closer browsers ignore) are repaired before parsing by pairing each closer with its block by the element nesting depth around it; a block whose element has ended and that only the next sibling's opener or an outer block's closer would close ends with its element. The result reports `block_markup_input_repaired_delimiters` naming each repaired block. Input whose delimiters cannot be paired this way keeps the behaviour above.

`FormatBridge::convertResult()` forwards the original options array to adapters and exposes the normalized context/provenance metadata on the returned `TransformerResult`.

The result envelope includes generic `metrics` for wrapper reporting: `input_bytes`, `block_count`, `fallback_count`, `diagnostic_count`, `transform_duration_ms`, and `output_bytes`.

`source_reports.html.source_provenance` exposes bounded source context for converted blocks: selector, safe source attributes, sanitized source fragment, ancestor context, nearby heading text, safe `data-*` attributes, and generic structure hints such as card-like or grid-like wrappers. `source_reports.html.structure_signals` records those card/grid/static layout hints separately so callers can inspect them without relying on block attributes.

`source_reports.conversion_report` exposes a compact generic projection for wrappers that previously reconstructed report slices from lower-level result fields. It includes fallback diagnostics, sanitized fallback context, event attribute projections, source/selector summaries, asset references, navigation candidates, presentation and structure signals, and metrics. Routes, navigation, menus, and theme writes are self-contained in `wordpress-site-plan/v3`; callers still own media imports, navigation entity creation, visual repair policy, and acceptance gates.

### Core Block Inventories

HTML conversion coverage and `source_reports.conversion_report` distinguish three inventories: `runtime_registered_blocks` contains the live `WP_Block_Type_Registry` core names, `bundled_snapshot_blocks` contains every block in the packaged metadata snapshots, and `supported_blocks` contains only transformer emitters with a contract verification. `runtime_registered_blocks` is `null` when no registry is loaded and `[]` when a live registry is present but has no core blocks; `runtime_available_blocks` remains the effective target inventory and uses bundled snapshot knowledge only when no registry is loaded. Live-only names remain `unclassified_runtime_blocks` and never become supported output.

Visual parity tooling should use the product-neutral report/config contracts in `docs/contracts/visual-parity-report.md`. The report covers source and target render metadata, viewports, optional screenshot paths, DOM candidate matches, computed-style deltas, optional visual diff metrics, severity, selector evidence, and recommendations. Button, menu, card, and form fields are modeled as generic UI facts rather than product-specific entities.

WordPress materializers that consume the self-contained `wordpress-site-plan/v3` contract should use `WordPressSitePlan\WordPressSitePlanView::fromResult()`. It preserves the exact canonical plan plus Gutenberg gaps, companion-plugin payload, font materialization metadata, and plan diagnostics while omitting the duplicated compiled-site, root asset, document, and block projections.

Capture tools describe what they observed in a rendered source (document variants, dialog and disclosure bindings, galleries, collection filters, glyph colour) with the producer-neutral capture-evidence vocabulary: `data-blocks-engine-capture-*` attributes and classes plus `blocks-engine-capture/*` sidecar schemas, published as `Contract\CaptureEvidence` and documented in [Capture evidence](docs/contracts/capture-evidence.md). Any capture producer may emit it.

Icon-only social rows carry a uniform glyph colour onto `core/social-links`. A captured `data-blocks-engine-capture-glyph-color` wins over decoding the icon image, and the attribute never reaches output; see [Social icon glyph colour](docs/glyph-color.md).

`HtmlTransformer` preserves syntax-highlight spans inside `<pre><code>` when they use safe inline tags and bounded attributes, while plain code remains escaped as text. Figure-wrapped testimonials and quote shapes are normalized to core quote or pullquote blocks with attribution from `cite`, `footer`, or `figcaption` content.

Use `FormatBridge::convertResult()` for format conversions and unsupported source or target format diagnostics:

```php
$result = (new FormatBridge())->convertResult($html, 'html', 'blocks')->toArray();

if ('failed' === $result['status']) {
    $diagnosticCode = $result['diagnostics'][0]['code'] ?? '';
}
```

`FormatBridge::normalize()`, `FormatBridge::toBlocks()`, and `FormatBridge::convert()` remain available for compatibility wrappers that must preserve older string or array return types. New consumers should prefer `convertResult()` and read `documents`, `blocks`, `serialized_blocks`, and `diagnostics` from the result envelope.

## Artifact Compiler Fallbacks

The artifact compiler accepts loose generated-site bundles and normalizes them into an explicit result envelope. Safe HTML entries are compiled through `HtmlTransformer` into native serialized block markup, Markdown falls back to `core/html` when a Markdown adapter is not loaded, and MDX support is partial: source documents are preserved while imports and JSX component references are exposed as inspectable metadata and warnings.

Unsupported or unsafe artifact inputs are reported through diagnostics instead of hidden best-effort behavior. Empty, absolute, or root-escaping paths are rejected; oversized files are ignored according to the source report limits; and a bundle with neither an HTML entry nor source documents fails with `missing_entry_html`.

## WordPress Site Plans

`WordPressSitePlan` projects a self-contained `blocks-engine/wordpress-site-plan/v3` materialization contract from a compiler result. Its normalized document metadata and generic reporting summaries let a consumer project reports from a resolved plan plus its own receipt, without reading the compiler envelope or source files. See [WordPress Site Plan v3](docs/contracts/wordpress-site-plan-v3.md) for the metadata shape, ordering, supported attributes, and resolver boundary.

## Parity Checks

Run the package contract, parity fixtures, and clean package-install proof with `composer test`. The checked-in fixtures assert current transformer behavior, and the install proof verifies that Composer can install `automattic/blocks-engine-php-transformer` from the `php-transformer/` package root without symlinking back to the working tree.

Browser contracts look for an executable `CHROME_PATH` override, then for Chrome or Chromium on `PATH`, then for a standard macOS app bundle. Playwright contracts can also use their installed bundled Chromium as a last resort. If no browser is found, required contracts fail with the setup hint; contracts with PHP-only assertions report that the browser checks were skipped.

Use `HeadlessChrome` for direct Chrome launches. It creates a fresh profile under its temp directory for each command and removes it at PHP shutdown (`domWhenPresent()` removes it when finished). If PHP itself is killed before shutdown, the profile stays in the temp directory, not in the user's Chrome data. Playwright manages its own temporary profiles.

Run the real WordPress materialization integration against a standard WordPress test-suite runtime with `REQUIRE_WP_TESTS=1 WP_TESTS_DIR=/path/to/wordpress-develop/tests/phpunit composer test:wordpress-integration`. Without `REQUIRE_WP_TESTS=1`, the command reports an explicit local skip when that runtime is unavailable. CI provisions WordPress `7.0.4`, MySQL `8.0.36`, and runs the required form of this command in `.github/workflows/php-transformer.yml`.

## Release Consumption

The package lives in a subtree of the Blocks Engine repository. Composer cannot discover a package whose `composer.json` is below the repository root from a plain monorepo VCS tag, so releases are published through Homeboy's native subtree publisher to [`Automattic/blocks-engine-php-transformer`](https://github.com/Automattic/blocks-engine-php-transformer), translating each configured monorepo release to the corresponding `vX.Y.Z` mirror tag. Packagist indexes the mirror.

This package intentionally omits `replace` and `provide` declarations for the older downstream package names. Those packages expose their own WordPress plugin bootstraps, functions, hooks, CLI commands, abilities, and product-shaped reports, so the canonical transformer package should not satisfy their Composer requirements directly.

Preferred downstream constraint from Packagist:

```sh
composer require automattic/blocks-engine-php-transformer:^0.4
```

If the first release is only available as a Blocks Engine monorepo archive, downstream consumers can avoid local path repositories with this repository entry, replacing `<release-tag>` with the pushed release tag:

```json
{
  "repositories": [
    {
      "type": "package",
      "package": {
        "name": "automattic/blocks-engine-php-transformer",
        "version": "0.1.0",
        "type": "library",
        "dist": {
          "type": "zip",
          "url": "https://codeload.github.com/Automattic/blocks-engine/zip/refs/tags/<release-tag>"
        },
        "autoload": {
          "psr-4": {
            "Automattic\\BlocksEngine\\PhpTransformer\\": "php-transformer/src/"
          }
        },
        "require": {
          "php": ">=8.3",
          "league/commonmark": "^2.5",
          "league/html-to-markdown": "^5.1"
        }
      }
    }
  ],
  "require": {
    "automattic/blocks-engine-php-transformer": "^0.1.0"
  }
}
```

Before the first tag is available, review branches may use a Composer VCS or path repository with an inline alias. Merge-ready downstream PRs should replace those review-only constraints with one of the no-local-path release shapes above.

### Release Readiness Checklist

Reviewer-safe checks before approving the first package release PR:

- Run `composer validate --strict` and `composer test` from `php-transformer/`.
- Confirm `VERSION`, `php-transformer.php`, and the intended tag all resolve to `0.1.0`.
- Confirm Packagist or the subtree split indexes `php-transformer/` as the package root, not the repository root.
- Confirm downstream merge candidates use `automattic/blocks-engine-php-transformer:^0.1.0` instead of path repositories, unpublished branches, or inline aliases.
- Keep the transformer metadata free of downstream wrapper package names, `replace`, and `provide` declarations.

Operator-only release checklist after the release-readiness PR merges:

- Choose the exact merged commit that should own the `0.1.0` tag.
- Run the Homeboy release dry-run from that merged commit.
- Create the package tag from the accepted release path.
- Publish or connect the Packagist/subtree-split package root if that is the chosen distribution path.
- Update downstream wrapper/product PRs from review-only constraints to tagged constraints.
- Decide whether GitHub Releases are part of this first package publication path.

Homeboy owns the local release preflight and subtree publication for this package through `php-transformer/homeboy.json`. Run Homeboy with `php-transformer/` as the component path so release automation detects the monorepo path and uses `php-transformer-v*` tags, without adding wrapper-package names to this package metadata.

Recommended post-merge dry-run:

```sh
homeboy release php-transformer --dry-run --skip-publish --no-github-release
```

When running from outside the package directory, pass the package path explicitly:

```sh
homeboy release php-transformer --path /path/to/blocks-engine/php-transformer --dry-run --skip-publish --no-github-release
```

Recommended first release command after the dry-run passes and the merge commit is ready to tag:

```sh
homeboy release php-transformer --skip-publish --no-github-release
```

Use `--skip-publish` because Composer/Packagist consumption should follow the repository tag, and use `--no-github-release` when GitHub Releases are not part of the first package publication path. Do not run release commands from downstream wrapper branches or while path repositories, unpublished branch constraints, or local-only evidence are still required by merge candidates.
