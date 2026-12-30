# Changelog

All notable changes to `@automattic/blocks-engine` will be documented in this file.

This project follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [0.3.14] - 2026-12-28

### Changed
- Add a browser-safe HTML to blocks core, with real menus and buttons

## [0.3.13] - 2026-12-04

### Fixed
- Carry only validated in-root files into generated themes

## [0.3.12] - 2026-12-04

### Fixed
- One SVG sanitizer for inline and standalone SVG

## [0.3.11] - 2026-12-04

### Fixed
- One URL scheme check for every emitted link

## [0.3.10] - 2026-12-04

### Changed
- Bound CSS engine work on hostile stylesheets

### Fixed
- Bound pattern-recognizer and report work on hostile HTML

## [0.3.9] - 2026-12-04

### Changed
- Route preserved and converted HTML through parser-based sanitization

## [0.3.8] - 2026-12-04

### Fixed
- Escape text written into block HTML and block comment attributes

## [0.3.7] - 2026-12-04

### Changed
- Route remote theme assets through one pinned, budgeted fetcher
- Validate source CSS values before emitting styles and theme presets

## [0.3.6] - 2026-11-14

### Fixed
- serialize icon-font social links with core-compatible attributes

## [0.3.5] - 2026-10-27

### Changed
- Preserve native text/video grids and editable Media Library videos

## [0.3.4] - 2026-10-26

### Changed
- Keep card and callout content through conversion and canonicalize

## [0.3.3] - 2026-10-13

### Changed
- neutral capture vocabulary for Blocks Engine capture evidence

## [0.3.2] - 2026-10-08

### Fixed
- retain static attributes on label hosts
- preserve associated label hosts

## [0.3.1] - 2026-09-23

### Fixed
- keep source block margins on paragraphs lowered from non-paragraph text

## Versioning

This package uses [Semantic Versioning](https://semver.org/). Deprecations are warned one minor version ahead of removal.

## [0.3.0] - 2026-09-23

### Added
- configure native component releases
- add region effect manifest

### Changed
- add provider-neutral form materializer seam
- centralize theme asset URL policy
- share one @font-face source parser
- run pnpm 11 on Node 22
- Preserve responsive site fidelity in artifact imports
- update canonicalize pool sentinel
- assert fixture87 round-trip output, not the fixture itself
- cover region manifest export
- Reduce decorative SVG preserve-dom fallbacks
- Preserve source nav anchor CSS on core navigation
- figma-transformer: improve FSE responsive parity
- blocks-engine: structured convert report (envelope + fallback inventory + metrics)

### Fixed

- `analyzeRuntimeRegionEffects` (unreleased) now fails closed on unparseable source — the manifest carries a single whole-source unit with `reason: 'parse_failed'` instead of an empty, effect-free-looking unit list — and its shared-state detection registers every binding a top-level statement contributes outside function bodies (destructuring, `function`/`class` declarations, loop heads, nested blocks), which previously escaped it and could mark shared-state effects as independently suppressible. `getElementById` targets that are not plain CSS identifiers are emitted as escaped `[id="…"]` selectors.
- declare the Node 22.13 floor pnpm 11 requires
- preserve button label span boundaries
- derive reveal neutralization from runtime evidence
- preserve core file validity
- normalize standalone SVG namespaces
- keep media-forward heroes native
- generate query loop for posts index
- aggregate repeated conversion diagnostics
- project flex anchor selectors through markers [AI: OpenAI GPT-5.6 Terra via OpenCode]
- keep flex button classes save-compatible [AI: OpenAI GPT-5.6 Terra via OpenCode]
- make region-effect analyzer fail closed and typed
- preserve custom property paint through Gutenberg save

## [0.2.2] - 2026-06-30

### Added

- `structuredStrategy` — a selectable reconstruction strategy that interprets the `SectionSpec` into clean, theme-styled canonical blocks first (`nativeDecision` → `renderCover`/`renderCardGrid`/`renderMediaText`/…), falling back to a verbatim `core/html` island only on coverage loss. Unlike the preserve-DOM default it does not preserve source classes or whole-section islands, so its output is self-contained and renders from the theme alone with no dependency on carried source CSS. This restores the pre-preserve-DOM fidelity for no-CSS-carry blocks pipelines (e.g. data-liberation's blocks reconstruct path) while leaving the carried-CSS paths (local-convert, theme-carry) on the existing default. Exposed from `@automattic/blocks-engine/theme`.

### Changed

- No change to default behavior. `reconstructNativeAggregate`'s default remains `defaultReconstructStrategy` (preserve-DOM); `structuredStrategy` is strictly additive and opt-in via `SectionRenderOptions.strategy`. The reconstruct/golden suite is byte-identical for callers that do not select it.

## [0.2.1] - 2026-06-29

### Changed

- The WordPress runtime (`@wordpress/block-library`, `@wordpress/blocks`, `@wordpress/block-serialization-default-parser`) is now compiled into a single self-contained CJS chunk shipped in `dist`, and `@wordpress/*` moved to `devDependencies`. A clean consumer install drops from ~491 MB to ~53 MB with no public API change. The runtime is loaded lazily through an internal resolver that prefers the bundle and falls back to real packages in development.
- Nine edit-only `@wordpress` leaf packages (icons, ui, dataviews, image-cropper, server-side-render, commands, preferences, notices, keyboard-shortcuts) are aliased to an empty stub at build time, since the engine never executes block `edit` components — only `save`, `transforms`, and attribute sourcing. Fidelity is unchanged: the full reconstruct/golden suite passes identically against the bundle.

### Fixed

- Aligned all `@wordpress/*` dependencies to a single coherent release, eliminating nested duplicate `node_modules` (previously a mismatched version set installed ~12 copies of some packages). This alone cut a clean install from ~2.0 GB to ~491 MB.

## [0.2.0] - 2026-06-29

### Added

- Static-HTML-to-block-theme reconstruction pipeline: section extraction, preserve-DOM-first reconstruction (native blocks that keep their source classes, with nested `core/html` islands for un-convertible elements), per-section rich-CSS routing, and content-addressed `lib-i` instance-style dedup.
- Carried source CSS is enqueued on the front end and loaded into the block editor via a generated `functions.php` (`add_editor_style`).
- Section extraction now captures designed non-heading bands such as marquees / ticker strips.
- Local and remote source images are carried into the theme, with SSRF and stored-XSS hardening on remote fetches.

### Fixed

- WordPress block gap is neutralized on carried full-bleed sections so they sit flush, while blocks added in the editor keep the default gap.
- Reveal-gated source CSS is neutralized so content is not left hidden.
- Lossy section source identity is preserved.

### Removed

- Unused `convert-semantic-sections` and `semantic-html` modules.

## [0.1.0] - 2026-06-24

### Added

- Async main convert API.
- `BlocksEngineError` for stable package errors.
- `/internals` subpath for supported internal consumers.
- `npx` CLI entrypoint.

### Fixed

- Export map now points to built `dist` artifacts.
