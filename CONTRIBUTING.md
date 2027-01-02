# Contributing

This repository is a monorepo of WordPress block tooling. Each package is developed and released independently:

- `packages/blocks-engine` — `@automattic/blocks-engine` (JS/TS engine + CLI)
- `php-transformer` — `automattic/blocks-engine-php-transformer` (Composer)
- `figma-transformer`

## Reporting bugs

Open an issue using the bug-report template. Include the package affected, the version, a minimal reproduction, and what you expected versus what happened.

## Developing `@automattic/blocks-engine`

```sh
cd packages/blocks-engine
pnpm install        # install dependencies (uses the committed lockfile)
pnpm build          # build dist via tsup
pnpm test           # run the vitest suite
```

The worker pool forks Node child processes, so a development environment must support `child_process` fork + IPC. When running tests or tools against the built output, run `pnpm build` first so the worker child file is present in `dist`.

## Pull requests

- Branch off `trunk`.
- Keep changes scoped to one package per PR where practical; CI runs per-package on paths under that package.
- Use Conventional Commits (`feat`, `fix`, `docs`, `build`, `test`, `refactor`, `chore`) with a package scope, e.g. `fix(blocks-engine): …`.
- Add or update tests for behavior changes. The suite must pass before review.
- Public API and `BlocksEngineError` `code` values are a stable contract — call out any change to them in the PR description and the package `CHANGELOG.md`.

## Homeboy Cook verification

The `blocks-engine-monorepo` root manifest declares the Cook gate. Homeboy discovers the three package IDs from their own manifests; the JavaScript package keeps the `blocks-engine` ID used for its release tags.

For a publishing Cook, use `--verify 'sh scripts/cook-changed-packages.sh __HOMEBOY_COOK_BASE_SHA__'`. Use `--no-component-lint-gate` when using this dispatcher so Homeboy does not also run the registered components' generic lint gates. Homeboy 0.579.2 or later uses the root manifest's coverage declaration to skip the separate `php-transformer` test gate when the dispatcher is included.

- PHP changes run PHPCS on changed PHP files covered by the ruleset (or the whole package when `phpcs.xml.dist`, `composer.json`, or `composer.lock` changes), plus PHPStan, the Composer lint contract, the parity fixtures, the related tests, and the production acceptance contract. Related tests are the changed ones and those that changed together with the same source files in their last 40 commits (`scripts/cook-related-php-tests.sh`). Changed browser tests run too. The whole suite and the four source topology baseline shards run on GitHub for every pull request, which cannot land without them. Changes to website fixtures or the acceptance matrix run that contract without the whole PHP suite. The PHP tests do not use pnpm, but some require system Chromium.
- JS changes run typecheck, build, and tests in both runtime modes. Only JS source, browser fixtures, or build/toolchain changes select the Playwright tests. The JS tests install PHP dependencies for the compiler without running PHP lint or tests.
- Figma changes run its Composer tests. Solved-fixture changes and PHP changes run the local compiler regression contracts.

The full solved-site promotion matrix, JS benchmarks, and Static Site Importer integration stay in GitHub Actions.

## Releasing

Releases are tagged per package (`blocks-engine-v*`, `php-transformer-v*`, `figma-transformer-v*`). Releases are automated by Homeboy on every push to `trunk`; see [Component releases](docs/release-components.md).
