#!/bin/sh
# Lists the php-transformer tests a change is likely to touch, one path per line:
# the changed tests, and those changed together with the same source files before.
set -eu
base=${1:?Usage: sh scripts/cook-related-php-tests.sh BASE}
history=40

{ git diff --name-only --no-renames "$base" -- php-transformer
  git ls-files --others --exclude-standard -- php-transformer; } | sort -u | while IFS= read -r file; do
    case $file in
        php-transformer/tests/*) printf '%s\n' "$file" ;;
        *)
            git log -n "$history" --no-merges --format=%H "$base" -- "$file" | while IFS= read -r commit; do
                git show --format= --name-only "$commit" -- php-transformer/tests
            done
            ;;
    esac
done | grep -E '^php-transformer/tests/(unit|contract)/[^/]+\.php$' | sort -u | while IFS= read -r file; do
    # Like tests/run.php, do not run fixture builders as standalone tests.
    case $file in *-fixture.php) continue ;; esac
    if [ -f "$file" ]; then printf '%s\n' "${file#php-transformer/}"; fi
done
