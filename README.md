# Dependency Purpose Explorer

DPE helps Laravel developers review a Composer dependency before removing its direct declaration. It shows where the dependency comes from, which code and configuration refer to it, and which existing tests are worth reviewing.

**Early access:** Try [v0.15.0-rc.2](https://github.com/jun-ishibashi/dpe/releases/tag/v0.15.0-rc.2) on the [BookStack example](docs/review-a-composer-pr.md) or on your own Laravel dependency removal PR. [Share what DPE helped you review](https://github.com/jun-ishibashi/dpe/issues/3). DPE reads project files. Use your normal runtime and test checks to decide whether a dependency can be removed safely.

## Why DPE?

Composer's `why` command helps explain which packages require another package. DPE adds application-level static evidence and review candidates for a proposed removal of a direct production requirement:

- Remaining dependency paths and relevant `replace`/`provide` declarations.
- References in PHP source and supported Laravel configuration, middleware routes and templates.
- Existing tests worth reviewing or running after the proposed change.
- Comparison of supplied before/after Composer manifests and locks.

For example, in our BookStack case study, removing the direct `laravel/socialite` declaration left the package in the lockfile via a transitive path. DPE reported `review-needed` and identified source and test references. Separate manual testing passed the targeted social authentication suite before and after the change, but BookStack still uses Socialite directly, so we would keep the explicit requirement. See [the experiment and its limitations](#real-world-example).

## Quick start

Requires PHP 8.2 or newer. Download or clone this repository and run from its root. No Composer install is needed to run DPE or inspect the bundled examples.

    php bin/dpe --version
    php bin/dpe scan --format=text --project=fixtures/laravel-mini
    php bin/dpe inspect monolog/monolog --format=text --include-source --project=fixtures/laravel-mini
    php bin/dpe impact dpe-fixture/discovered --change=drop-direct --project=fixtures/benchmark

Point --project at a Laravel project with composer.json and composer.lock. Add --format=json for structured evidence and the full list of matches. To compare an existing before/after pair of Composer files, use:

    php bin/dpe impact vendor/package --change=drop-direct --project=/path/to/before --after=/path/to/after

The report distinguishes a removed declaration from a removed locked package. It also warns when a manifest and its lock have different Composer content hashes.

[Try a published BookStack change](docs/review-a-composer-pr.md) to see the output on real before/after checkouts and apply the same steps to your own PR.

## Example output

The following are selected lines from the bundled fixtures, verified by the [PHP 8.2 CI job](https://github.com/jun-ishibashi/dpe/actions/runs/46211623447/job/141186409116). They are excerpts, not complete reports.

```sh
php bin/dpe inspect monolog/monolog --format=text --include-source --project=fixtures/laravel-mini
```

```text
  Monolog\Logger (construction) — app/Providers/FixtureServiceProvider.php:17
  Monolog\Handler\NullHandler (construction) — app/Providers/FixtureServiceProvider.php:17
```

```sh
php bin/dpe impact monolog/monolog --change=drop-direct --project=fixtures/laravel-mini
```

```text
  Project → laravel/framework → monolog/monolog
```

The first excerpt points to code to review; the second shows a remaining dependency path. Neither establishes that removing a declaration is safe.

## Real-world example

Could BookStack drop its direct requirement on `laravel/socialite`? We tried this proposed change in a temporary copy of the Composer files from [BookStack at `e7d2f6b`](https://github.com/BookStackApp/BookStack/tree/e7d2f6bfe71d2bc4ad39c786e509777f578ba5f8) using DPE 0.15.0-rc.2, PHP 8.5.3, and Composer 2.9.5.

    php bin/dpe impact laravel/socialite --change=drop-direct --project=/path/to/bookstack

DPE returned `review-needed`. It found a remaining path through `socialiteproviders/discord` and `socialiteproviders/manager`, along with 10 references across 9 source locations. Two lines in the report give the reviewer a starting point.

| DPE finding | What to verify after the change |
| --- | --- |
| [`app/Config/app.php:154`](https://github.com/BookStackApp/BookStack/blob/e7d2f6bfe71d2bc4ad39c786e509777f578ba5f8/app/Config/app.php#L154) | Check that the configured `Socialite` facade still resolves. |
| [`tests/Auth/SocialAuthTest.php:259`](https://github.com/BookStackApp/BookStack/blob/e7d2f6bfe71d2bc4ad39c786e509777f578ba5f8/tests/Auth/SocialAuthTest.php#L259) | Run this test file on the changed checkout. It covers social login, registration, and account linking using mocks. |

Manual review also identified provider credentials and callback URLs in [`app/Config/services.php`](https://github.com/BookStackApp/BookStack/blob/e7d2f6bfe71d2bc4ad39c786e509777f578ba5f8/app/Config/services.php#L25-L37). DPE did not list those settings. Check them and try a sign-in with an enabled provider in a test environment.

We ran Composer's removal and compared the resulting lock with DPE's `--after` option. The direct requirement disappeared, Socialite stayed at `v5.30.0`, and the locked package list and versions stayed the same.

On 2026-11-28, we installed the before and after lockfiles in separate BookStack checkouts. We used PHP 8.5.3, PHPUnit 12.5.38, and MySQL 8.4.11, with a separate database for each checkout. Both databases were migrated and seeded with BookStack's `DummyContentSeeder`. We ran `php vendor/bin/phpunit --testdox tests/Auth/SocialAuthTest.php` in each checkout.

| SocialAuthTest coverage | Before removal | After removal |
| --- | --- | --- |
| Social login | Passed | Passed |
| Social registration | Passed | Passed |
| Account linking and unlinking | Passed | Passed |
| Full test file | 10 passed, 72 assertions | 10 passed, 72 assertions |

The suite uses mocked OAuth providers. In a separate local HTTP check, both checkouts returned the GitHub sign-in link and generated an authorization redirect to GitHub with the expected callback URL and an OAuth state parameter. This check used placeholder client credentials and stopped at the redirect. Live OAuth consent, token exchange, and the resulting BookStack session remain unverified, as does the rest of the BookStack test suite.

BookStack still uses Socialite directly in its authentication code, so we would keep the explicit requirement.

To reproduce the lock comparison, run these commands from the DPE checkout:

    bookstack=/path/to/bookstack
    after=$(mktemp -d)
    cp "$bookstack/composer.json" "$bookstack/composer.lock" "$after/"
    composer --working-dir="$after" --no-plugins --no-scripts --no-interaction remove laravel/socialite --no-install --minimal-changes
    php bin/dpe impact laravel/socialite --change=drop-direct --project="$bookstack" --after="$after"

## Scope

DPE reads project files. It does not run Composer, boot the app, run its tests, or edit source. Package use, route and template matches, and existing tests are review evidence. A project may use dynamic registration, directories, or patterns that DPE cannot follow. A clean report does not certify that removal is safe. Only review of dropping a direct production dependency is supported in this prerelease. The before/after comparison reads already supplied snapshots and does not predict an upgrade or replacement.

## Development

    bash scripts/check-cli.sh

Early-access feedback is welcome via [GitHub Issues](https://github.com/jun-ishibashi/dpe/issues). When reporting an issue, include the DPE and PHP versions, the command, the expected and observed result, and a minimal example with credentials and private code removed.

## License

The DPE source and bundled synthetic examples are distributed under the [MIT License](LICENSE). The fixture lockfiles reference third-party packages under their own licenses. Third-party package files are not included.

## 日本語

DPEはLaravel／Composerの依存変更レビューを補助する読み取り専用CLIです。上記の手順で、依存経路、ルートや設定の根拠、変更後に確認するテスト候補を表示できます。対象アプリの起動やテスト実行は行いません。
