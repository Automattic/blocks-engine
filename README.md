# Blocks Engine

Blocks Engine is a collection of tools for generating, transforming, and materializing WordPress blocks.

## Packages

- [`@automattic/blocks-engine`](packages/blocks-engine/) - JavaScript primitives for transforming content into WordPress-native block outputs.
- [`php-transformer`](php-transformer/) - PHP primitives for converting HTML, Markdown, and generated website artifacts into WordPress-native block outputs.
- [`figma-transformer`](figma-transformer/) - PHP primitives for converting Figma `.fig` archives and Figma-derived scenegraphs into static HTML website artifacts with parity diagnostics.

Artifact compilation also emits the self-contained [`wordpress-site-plan/v3`](php-transformer/docs/contracts/wordpress-site-plan-v3.md) block-theme materialization contract. See the [contract directory](php-transformer/docs/contracts/) for the current schemas and archived versions.

The [Figma-to-WordPress acceptance matrix](php-transformer/docs/contracts/figma-wordpress-acceptance-matrix-v2.md) consumes that handoff through generic, configurable materialization providers and attributes parity independently across Figma-to-HTML, HTML-to-WordPress, and end-to-end boundaries.

## Fixtures and the import stack

[`fixtures/`](fixtures/websites/README.md) holds the shared corpus of static sites. [Static Site Importer](https://github.com/Automattic/static-site-importer) imports them into WordPress with its [fixture matrix](https://github.com/Automattic/static-site-importer/blob/main/docs/lab/fixture-matrix.md) and decides which are solved; a pull request here that changes `php-transformer/` or `fixtures/solved/` runs that check in CI.

[Homeboy](https://github.com/Extra-Chill/homeboy) runs the automation around both repositories: releases, CI gates and matrix runs. The packages here don't depend on it. See [where Homeboy fits](https://github.com/Automattic/static-site-importer/blob/main/docs/architecture/stack.md#where-homeboy-fits).
