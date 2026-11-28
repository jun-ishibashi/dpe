#!/usr/bin/env bash
set -euo pipefail

root=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
cd "$root"

php -v
php -l bin/dpe
find src tests -name '*.php' -type f -print0 |
    while IFS= read -r -d '' file; do
        php -l "$file"
    done

php tests/inventory.php
php bin/dpe --help | grep -F 'dpe impact'
fixture='--project=fixtures/laravel-mini'
php bin/dpe scan "$fixture" --format=json | php -r '
    $scan = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    if (!in_array("monolog/monolog", array_column($scan["packages"], "name"), true)) {
        throw new RuntimeException("Expected Monolog in the bundled fixture.");
    }
'
php bin/dpe inspect monolog/monolog "$fixture" --format=text --include-source |
    grep -F 'app/Providers/FixtureServiceProvider.php:17'
php bin/dpe impact monolog/monolog --change=drop-direct "$fixture" |
    grep -F 'Project → laravel/framework → monolog/monolog'
php bin/dpe impact dpe-fixture/discovered --change=drop-direct --project=fixtures/benchmark |
    grep -F 'GET /fixture/middleware — fixture.marker'
php bin/dpe impact dpe-fixture/discovered --change=drop-direct --project=fixtures/benchmark |
    grep -F 'GET /fixture/review/grouped — fixture.review [group]'
php bin/dpe impact dpe-fixture/discovered --change=drop-direct --project=fixtures/benchmark |
    grep -F 'fixture.inner → fixture.marker'
php bin/dpe impact dpe-fixture/discovered --change=drop-direct --project=fixtures/benchmark |
    grep -F 'fixture.legacy → fixture.legacy-marker (app/Http/Kernel.php:14)'

temp=$(mktemp -d)
trap 'rm -rf -- "$temp"' EXIT
after="$temp/after snapshot"
mkdir -- "$after"
cp -- fixtures/laravel-mini/composer.lock "$after/composer.lock"
php -r '
    $manifest = json_decode(file_get_contents("fixtures/laravel-mini/composer.json"), true, 512, JSON_THROW_ON_ERROR);
    unset($manifest["require"]["monolog/monolog"]);
    file_put_contents($argv[1], json_encode($manifest, JSON_THROW_ON_ERROR));
' "$after/composer.json"
php bin/dpe impact monolog/monolog --change=drop-direct "$fixture" --after="$after" --format=json |
    php -r '
        $impact = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR)["impact"];
        $target = $impact["post_change"]["target"];
        if ($target["after_requirement"] !== null || !$target["after_lock"]
            || $target["before_lock"] !== $target["after_lock"] || $impact["post_change"]["runtime_verified"]
            || $impact["post_change"]["manifest_hash_status"] !== ["before" => "matches", "after" => "mismatch"]) {
            throw new RuntimeException("Expected the removed declaration and retained lock entry.");
        }
    '
