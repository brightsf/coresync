#!/usr/bin/env bash
# Run under heavy-run.sh on shared dev. Arguments are an Okay 4.5.2 host with vendor and the Pedrollo theme checkout.
set -euo pipefail
if [ "$#" -ne 2 ]; then
    echo 'usage: frontend.sh <okay-4.5.2-root> <pedrollo-theme-checkout>' >&2
    exit 2
fi
here=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
repo=$(cd "$here/../.." && pwd)
okay=$(cd "$1" && pwd)
theme=$(cd "$2" && pwd)
exec docker run --rm --network none --name "coresync-category-feature-front-$$" \
    -v "$repo:/workspace:ro" -v "$okay:/okay:ro" -v "$theme:/theme:ro" php:7.4-cli \
    php /workspace/tools/category-feature-settings/frontend-test.php /workspace /okay /theme
