# Component Releases

The `release.yml` workflow takes the current `trunk` tip, runs the tests of
each package that changed since its last release, and releases exactly that
commit. A package whose tests fail is not released. Commits that land meanwhile
ship in the next run; Homeboy merges the release commit back into `trunk`. The
release jobs are serialized because each one pushes to `trunk`.

## Import corpus

`php-transformer` also waits for the import corpus: real sites, imported with
the exact commit and compared with the last release. The `corpus` job asks for
it by setting the commit status `import-loop/corpus` to `pending` with a
description that starts with `release:`. The
[import loop](https://github.com/Automattic/static-site-importer/blob/main/docs/lab/import-loop.md)
measures the commit on its Lab machine and answers with the same status.

- **A site got worse:** nothing is released. Fix it on `trunk`; the next run
  measures the new tip.
- **No verdict within 90 minutes:** the job fails. The request stays open, so
  re-run the job once the Lab has answered.
- **The Lab is down and a release can't wait:** run the workflow by hand with
  `dry-run` off and `skip-corpus` on.

## Native Publication

- `@automattic/blocks-engine` is released through the Node.js Homeboy extension;
  it does not reach npm yet (see [Registry credentials](#registry-credentials)).
- `php-transformer` creates its WordPress release archive and publishes the
  `php-transformer/` prefix to
  `Automattic/blocks-engine-php-transformer`. Its source
  `php-transformer-vX.Y.Z` tag becomes `vX.Y.Z` in the mirror.
- `figma-transformer` retains GitHub tag/archive release while registry
  publication remains disabled until standalone Packagist provisioning in
  #1364 exists.

The last job of `release.yml` mirrors the package's `trunk`
branch with one supported `homeboy-action` invocation. Credentials and host
verification are owned by the action; the consumer does not configure an
ssh-agent, write keys or known hosts, or run `git push`.

Blocks Engine does not notify Static Site Importer or any other consumer. The
repositories are decoupled: consumers resolve published coordinates from the
mirror repository, npm registry, or release tags themselves.

## Pins

`release.yml` holds the pins; this page does not repeat the versions. Each job
pins three things:

- `uses:` and `action-ref` select the same `Extra-Chill/homeboy-action` release.
- `extension-ref` is a release tag in the `Extra-Chill/homeboy` monorepo for the
  extension that component declares: `nodejs` for `packages/blocks-engine`,
  `wordpress` for the two PHP packages. Leaving it empty installs the default
  branch instead of a release.

## Mirror and Packagist

Packagist indexes the read-only mirror
`Automattic/blocks-engine-php-transformer`, never this monorepo. Issues stay
disabled there. `php-transformer/tests/packaging/dist-shape.php` checks what the
published package contains.

Plugins that ship the package inside a ZIP own any dependency prefixing; the
package itself is published unprefixed.

`php-transformer/tools/packagist-split/backfill.sh` remains only as disaster recovery after loss of
the mirror repository. It calls the same native Homeboy subtree command for
each historical `php-transformer-v*` source tag and for `origin/trunk`; routine
trunk mirroring uses the job above.

## Registry Credentials

The PHP subtree destination uses the existing
`PHP_TRANSFORMER_MIRROR_DEPLOY_KEY` repository secret through the action's
`ssh-key` input. GitHub host verification is pinned in the workflow.

Releases of `@automattic/blocks-engine` are GitHub releases with an attached
tarball. They do not reach npm: the newest version there is 0.2.2, from June
2026, because the repository has no npm publishing credential. Install a newer
version from the release tarball.

## Required Secrets

- `PHP_TRANSFORMER_MIRROR_DEPLOY_KEY`: a deploy key with write access to
  `Automattic/blocks-engine-php-transformer`.
- `HOMEBOY_APP_ID` and `HOMEBOY_APP_PRIVATE_KEY`: optional; they make release
  commits and tags use a GitHub App identity.
