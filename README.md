# Dependency Purpose Explorer

DPE helps Laravel developers review a Composer dependency before removing its direct declaration. It shows where the dependency comes from, which code and configuration refer to it, and which existing tests are worth reviewing.

## Quick start

Requires PHP 8.2 or newer. Download or clone this repository and run from its root. No Composer install is needed to run DPE or inspect the bundled examples.

    php bin/dpe --version
    php bin/dpe scan --format=text --project=fixtures/laravel-mini
    php bin/dpe inspect monolog/monolog --format=text --include-source --project=fixtures/laravel-mini
    php bin/dpe impact dpe-fixture/discovered --change=drop-direct --project=fixtures/benchmark

Point --project at a Laravel project with composer.json and composer.lock. Add --format=json for structured evidence and the full list of matches. To compare an existing before/after pair of Composer files, use:

    php bin/dpe impact vendor/package --change=drop-direct --project=/path/to/before --after=/path/to/after

The report distinguishes a removed declaration from a removed locked package. It also warns when a manifest and its lock have different Composer content hashes.

## Scope

DPE reads project files. It does not run Composer, boot the app, run its tests, or edit source. Package use, route and template matches, and existing tests are review evidence. A project may use dynamic registration, directories, or patterns that DPE cannot follow. A clean report does not certify that removal is safe. Only review of dropping a direct production dependency is supported in this prerelease. The before/after comparison reads already supplied snapshots and does not predict an upgrade or replacement.

## Development

    bash scripts/check-cli.sh

When reporting an issue, include the DPE and PHP versions, the command, the expected and observed result, and a minimal example with credentials and private code removed.

## License

The DPE source and bundled synthetic examples are distributed under the [MIT License](LICENSE). The fixture lockfiles reference third-party packages under their own licenses. Third-party package files are not included.

## 日本語

DPEはLaravel／Composerの依存変更レビューを補助する読み取り専用CLIです。上記の手順で、依存経路、ルートや設定の根拠、変更後に確認するテスト候補を表示できます。対象アプリの起動やテスト実行は行いません。
