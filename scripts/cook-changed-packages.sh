#!/bin/sh
# Homeboy runs this gate from the repository root, with the Cook base bound.
set -eu
base=${1:?Usage: sh scripts/cook-changed-packages.sh BASE}

changed() {
    if git diff --quiet --no-renames "$base" -- "$@"; then
        return 1
    else
        status=$?
        [ "$status" -eq 1 ] || exit "$status"
    fi
}

install_php() {
    composer --working-dir="$1" install --no-interaction --prefer-dist --no-progress
}

check_topology() (
    # Match the topology matrix in .github/workflows/php-transformer.yml.
    shards=4
    baseline=tools/topology-diff/baseline.json
    reports=$(mktemp -d)
    trap 'rm -rf "$reports"' EXIT
    trap 'exit 1' HUP INT TERM

    set --
    shard=1
    # Bound each wait with the same time limit as the CI topology job.
    while [ "$shard" -le "$shards" ]; do
        COMPOSER_PROCESS_TIMEOUT=0 timeout -k 10s 30m composer topology-diff -- \
            --shard "$shard/$shards" --baseline "$baseline" \
            --output "$reports/shard-$shard.json" --top 0 > "$reports/shard-$shard.log" 2>&1 &
        set -- "$@" "$!"
        shard=$((shard + 1))
    done

    failed=0
    shard=1
    regenerate="composer topology-diff -- --update-baseline $baseline"
    for pid do
        if wait "$pid"; then
            printf 'Source topology shard %s/%s matches the baseline.\n' "$shard" "$shards"
        else
            failed=1
            {
                printf 'Source topology shard %s/%s failed:\n' "$shard" "$shards"
                cat "$reports/shard-$shard.log" || :
                if ! grep -Fq -- "$regenerate" "$reports/shard-$shard.log"; then
                    printf 'To regenerate from php-transformer: %s\n' "$regenerate"
                fi
                printf '%s\n' 'Regenerating the baseline is right only when the change is intended and no score got worse.'
            } >&2
        fi
        shard=$((shard + 1))
    done
    return "$failed"
)

php_package=false
js_package=false
figma_package=false
acceptance=false
solved=false

php_untracked=$(git ls-files --others --exclude-standard -- php-transformer)
if [ -n "$php_untracked" ] || changed php-transformer .github/workflows/php-transformer.yml; then php_package=true; fi
if changed packages/blocks-engine .github/workflows/js.yml; then js_package=true; fi
if changed figma-transformer .github/workflows/figma-transformer.yml; then figma_package=true; fi
if "$php_package" || changed scripts/production-acceptance-matrix.php \
    tests/contract/production-acceptance-matrix.php fixtures/websites; then
    acceptance=true
fi
if changed php-transformer fixtures/solved .github/workflows/solved-fixture-regression.yml; then
    solved=true
fi

# JS save-validity tests call the PHP compiler. Hydrate it once, even on a
# mixed change; this does not select the PHP package's test or lint suite.
if "$php_package" || "$js_package" || "$acceptance" || "$solved"; then
    install_php php-transformer
fi
if "$php_package"; then
    (
        cd php-transformer
        composer validate --strict
        if changed phpcs.xml.dist composer.json composer.lock; then
            composer lint:php
        else
            paths=$(mktemp)
            trap 'rm -f "$paths"' EXIT
            set -- ':(glob)src/**/*.php' ':(glob)dev/**/*.php' ':(glob)tests/**/*.php' \
                ':(glob)tools/**/*.php' php-transformer.php
            git diff --name-only -z --no-renames --relative --diff-filter=d "$base" -- "$@" > "$paths"
            git ls-files -z --others --exclude-standard -- "$@" >> "$paths"
            xargs -0 sh -ec '
                for file do
                    shift
                    [ ! -f "$file" ] || set -- "$@" "./$file"
                done
                [ "$#" -eq 0 ] || composer lint:php -- "$@"
            ' sh < "$paths"
        fi
        composer lint:types
        composer test:lint
        check_topology
        BLOCKS_ENGINE_TEST_JOBS="${BLOCKS_ENGINE_TEST_JOBS:-4}" composer test
    )
fi
if "$acceptance"; then
    php tests/contract/production-acceptance-matrix.php
fi
if "$solved" && ! "$php_package"; then
    # The PHP suite already runs these contracts. For fixture-only changes,
    # run the local compiler regressions without the CI-only SSI matrix.
    php php-transformer/tests/contract/branding-link-richtext-reset.php
    php php-transformer/tests/contract/inline-layout-carrier-child-combinator.php
    php php-transformer/tests/unit/design-system-usage-derivation.php
fi
if "$figma_package"; then
    install_php figma-transformer
    (
        cd figma-transformer
        composer validate --strict
        composer test
    )
fi
if "$js_package"; then
    browser=false
    # Select browser coverage for source, fixtures and runtime build inputs,
    # but not for docs, examples or benchmark-only changes.
    if changed packages/blocks-engine/src packages/blocks-engine/build \
        packages/blocks-engine/scripts/build-wp-runtime.mjs \
        packages/blocks-engine/package.json packages/blocks-engine/pnpm-lock.yaml \
        packages/blocks-engine/pnpm-workspace.yaml packages/blocks-engine/.npmrc \
        packages/blocks-engine/tsconfig.json packages/blocks-engine/tsup.config.ts \
        packages/blocks-engine/vitest.config.ts; then
        browser=true
    fi
    (
        cd packages/blocks-engine
        pnpm install --frozen-lockfile
        pnpm typecheck
        pnpm build
        # pnpm test and test:bundle already exclude the standalone SVG test.
        # Two other specs launch Chromium, so exclude them for non-browser diffs.
        set --
        if "$browser"; then
            pnpm exec playwright install chromium
            pnpm test:svg-decode
        else
            set -- --exclude src/wp/__tests__/video-grid-layout.test.ts \
                --exclude src/wp/__tests__/associated-label-save-validity.test.ts
        fi
        pnpm test "$@"
        # Use the bundle just built above instead of rebuilding via test:bundle.
        BLOCKS_ENGINE_WP_RUNTIME=bundle BLOCKS_ENGINE_WP_RUNTIME_PATH="$PWD/dist/wp-runtime.cjs" \
            pnpm test "$@"
        size=$(du -m dist/wp-runtime.cjs)
        test "${size%%[[:space:]]*}" -le 30
    )
fi
