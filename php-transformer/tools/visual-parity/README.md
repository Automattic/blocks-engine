# Visual Parity Probe Engine

Generic probe extraction for comparing a source static HTML fixture against a transformed or materialized target output. The utility is product-neutral and does not require WordPress.

## Install

```sh
npm install
npx playwright install chromium
```

Run from `php-transformer/tools/visual-parity/`.

## CLI

```sh
node bin/visual-parity.mjs \
  --source tests/fixtures/source.html \
  --target tests/fixtures/target.html \
  --viewport 390x844 \
  --viewport desktop=1280x720 \
  --selector primary=.primary-link \
  --output tmp/visual-parity-smoke.json
```

Equivalent JSON config:

```json
{
  "source": "tests/fixtures/source.html",
  "target": "tests/fixtures/target.html",
  "viewports": [
    { "name": "mobile", "width": 390, "height": 844 },
    { "name": "desktop", "width": 1280, "height": 720 }
  ],
  "selectors": [
    { "name": "primary", "selector": ".primary-link" }
  ],
  "output": "tmp/visual-parity-smoke.json"
}
```

Then run:

```sh
node bin/visual-parity.mjs --config visual-parity.config.json
```

## DOM box provider

`bin/dom-box-provider.mjs` captures per-node DOM boxes for Homeboy's `artifact-origin dom-boxes` flow. Node identity is keyed off a configurable attribute, so the provider is product-neutral and not tied to any single source format.

Install the tool dependencies and Chromium browser once per checkout:

```sh
npm ci --prefix php-transformer/tools/visual-parity
npm --prefix php-transformer/tools/visual-parity run install:browsers
node php-transformer/tools/visual-parity/bin/dom-box-provider.mjs --preflight
```

Capture DOM-box evidence for a generated static HTML artifact root. This command needs a Homeboy older than v0.438.0, which removed `homeboy tunnel` ([#10789](https://github.com/Automattic/blocks-engine/issues/10789)); on a current one, serve the directory yourself and use the `HOMEBOY_DOM_BOX_BASE_URL` form below:

```sh
HOMEBOY_DOM_BOX_CAPTURE_COMMAND='node php-transformer/tools/visual-parity/bin/dom-box-provider.mjs' \
homeboy tunnel artifact-origin dom-boxes \
  --root=<artifact-root> \
  --entrypoint=index.html \
  --report=<report.json>
```

The artifact directory must contain `index.html` and any referenced CSS/assets. Keep committed docs and PR descriptions on placeholders such as `<artifact-root>`; put machine-local paths only in local operator notes.

The report is repeatable when the artifact root, entrypoint, browser version, viewport defaults, and node identity attributes stay fixed. Attach the JSON report to the Homeboy run, issue, or PR evidence surface so the next operator can compare generated HTML structure and positions without re-running the full transform.

The fixture matrix runner preflights this provider before running transforms when DOM-box capture is enabled, so missing Node dependencies or Playwright browser installs fail fast with the install command above instead of producing partial matrix artifacts.

```sh
HOMEBOY_DOM_BOX_BASE_URL=https://example.test \
HOMEBOY_DOM_BOX_PAGE_PATHS_JSON='["/index.html"]' \
node bin/dom-box-provider.mjs --node-id-attr=data-node-id --node-name-attr=data-node-name
```

| Setting | Env var | Flag | Default |
| --- | --- | --- | --- |
| Node id attribute | `HOMEBOY_DOM_BOX_NODE_ID_ATTR` | `--node-id-attr` | `data-node-id` |
| Node name attributes | `HOMEBOY_DOM_BOX_NODE_NAME_ATTR` | `--node-name-attr` | `data-node-name` |

The node id attribute drives element enumeration, selector generation, and id reads. Node name attributes are tried in order; `aria-label` is always appended as a final generic fallback. Callers with different emitter contracts supply their own attributes explicitly.

## Screenshot provider

`bin/screenshot-provider.mjs` captures PNG screenshots for static HTML pages served from an artifact-origin base URL and writes a JSON manifest to stdout.

```sh
HOMEBOY_SCREENSHOT_BASE_URL=https://example.test \
HOMEBOY_SCREENSHOT_PAGE_PATHS_JSON='["/index.html"]' \
HOMEBOY_SCREENSHOT_OUTPUT_DIR=tmp/screenshots \
node bin/screenshot-provider.mjs --viewport=1440x900
```

Equivalent flag-only form:

```sh
node bin/screenshot-provider.mjs \
  --base-url=https://example.test \
  --page-path=/index.html \
  --output-dir=tmp/screenshots \
  --viewport=1440x900
```

Expected PNG paths are deterministic from page paths, for example `tmp/screenshots/index.html.png`. The stdout manifest uses schema `blocks-engine.visual-parity.screenshots.v1` and records each `page_path`, `page_url`, PNG `path`, `filename`, and `exists` flag.

## Output

The JSON report includes normalized config, source and target probe snapshots, and a deterministic comparison summary. Default probes cover button, link, nav/menu, and card-like candidates. Each match records text, href, bounding box, and computed styles for display, color, background color, border, border radius, padding, font size, and font weight.

## Differential CSS corpus

`differential/` generates small seeded pages, converts each one with the real PHP transformer, renders source and output in Chromium, and compares them element by element.

```sh
npm run differential                                   # seed 1, 200 cases
npm run differential -- --seed 7 --count 50 --families cascade,layout
npm run differential -- --pinned-only                  # pinned regression cases only
npm run differential -- --out tmp/differential-cases   # write failing cases as HTML
```

Options: `--seed`, `--count`, `--families` (`selectors`, `cascade`, `layout`, `box-type`, `recognizers`), `--viewports` (default `390,1440`), `--compose-rate` (default `0.35`), `--case <ids>`, `--pinned`, `--pinned-only`, `--report` (default `tmp/differential-report.json`), `--out <dir>`, and `--quiet`. The run prints a JSON summary and exits 0 whatever the cases find. It exits non-zero only when the harness fails (bad options, PHP or Chromium unavailable).

How it works:

- `random.mjs` provides the seeded PRNG. A case depends only on the seed and its index.
- `grammar.mjs` is the shared case grammar: element budget (at most 15 elements per case), stable marker ids `dx<n>`, text markers, mixed-case custom properties, value and unit pools, and `@media` / `@layer` wrapping.
- `families/*.mjs` hold one generator per family. Each exports `{ name, features, generate(builder, budget) }` and tags the case `family` and `family:feature`. A case uses one family, or two composed families with their tags merged.
- `transform-worker.php` is one long-lived PHP process that speaks NDJSON on stdin/stdout. `transformer.mjs` drives it.
- `render.mjs` uses one Chromium instance and two reused pages. Elements are matched by id, which the transformer keeps as the block anchor. When the id moved to a wrapper, matching uses the same-tag element inside it, then the text marker, then the decoded image `src`. Computed styles and boxes are compared at each viewport.
- `pinned.mjs` holds minimal pages for fixed bugs: #1914 (`:where()` specificity), #2183 (custom property case), #1837 (custom property declared in `@media`) and #1941 (grid automatic minimum size). `tests/differential-corpus.mjs` asserts they pass, and runs in `npm test`.

The report (schema `blocks-engine/php-transformer/differential-report/v1`) has:

- `seed` and `options`.
- `summary`.
- `cases`: id, family, tags, pass, per-viewport per-element per-property `diffs`, `missing` elements, `failing_features`, and informational `editability` metrics (raw HTML blocks, empty wrappers, max nesting depth, generated geometry classes).
- `failures_by_tag_set`: failures grouped by the case's coarse tag set.
- `failures_by_feature_set`: failures grouped by the features behind the differing elements. These are the features that created the elements or own rules matching them or an ancestor.
- `failures_by_tag`: per-tag failure rates.

Each group names its smallest failing case. With the same seed and options the report is byte-identical.

To promote a failure, take `<out>/<case>.html`, which is the standalone source page with its diffs in a header comment, reduce it, and add a focused test under `tests/`. `<case>.converted.html` holds the transformer output for comparison. To add a feature, add a builder to a family and list its name in `features`.

## Smoke Test

```sh
npm test
```

The suite includes an anchor-paired layout-shell regression. It compiles the
engine's editor CSS, renders the source and the stable Gutenberg `InnerBlocks`
wrapper topology in Chromium, then compares bounding boxes and computed
positioning for an absolute-background/content sibling pair. This catches
catastrophic editor geometry without relying on screenshots.

It is not a disposable-WordPress integration harness: Gutenberg bootstrapping,
plugin registration, and editor-canvas loading remain an integration boundary.
The test deliberately keeps that boundary small while exercising the generated
CSS in a browser against the exact wrapper topology the compatibility layer
owns.

## Native emoji in a generated WordPress theme

The opt-in `native-emoji-wordpress.mjs` regression uses a real, disposable WordPress
site and Gutenberg editor. Provision an administrator, install the PHP package's
Composer dependencies, and materialize the fixture through WP-CLI:

```sh
wp --path=<disposable-wordpress> eval-file <checkout>/php-transformer/tools/visual-parity/tests/native-emoji-setup.php > <site-config.json>
BE_EMOJI_SITE=<site-config.json> \
BE_EMOJI_USER=<administrator> BE_EMOJI_PASSWORD=<password> \
BE_EMOJI_EVIDENCE=<report.json> \
composer --working-dir=<checkout>/php-transformer visual:native-emoji-wordpress
```

The setup activates a generated theme and publishes the neutral fixture as its
front page. The browser selects core's emoji-fallback branch using the cached
support-test result, then checks native characters, authored line boxes, following
text placement and container height at 390, 768 and 1440 pixels. It also edits an
imported `core/paragraph` through Gutenberg, saves, reloads and checks the editor
and frontend against the correspondingly edited source at all three widths.
The phone frontend uses the iPhone 17 browser profile; editor canvas widths are
controlled independently of the surrounding admin chrome. A failing comparison
writes its evidence before exiting nonzero.
