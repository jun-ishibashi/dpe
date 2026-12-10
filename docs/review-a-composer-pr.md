# Review a Composer removal PR with DPE

Use this walkthrough to see what DPE adds to a dependency review. It uses BookStack's published PDF export changes. You need Git and PHP 8.2 or later. Composer 2 is optional for the comparison.

## Try it on a public change

Run these commands from a [DPE v0.15.0-rc.2 checkout](https://github.com/jun-ishibashi/dpe/releases/tag/v0.15.0-rc.2). They fetch two BookStack revisions into a temporary directory. The example reads those checkouts and can run without installing BookStack dependencies or starting the application.

```sh
trial=$(mktemp -d)
before=d949b97cc1ecce11983509f4b0c15ffade59412f
after=e1149a27e97e9104546d2fb20e58486c4d4f2bde
git init -q "$trial/bookstack"
git -C "$trial/bookstack" fetch --depth=1 --no-tags https://github.com/BookStackApp/BookStack.git "$before" "$after"
git -C "$trial/bookstack" worktree add --detach "$trial/before" "$before"
git -C "$trial/bookstack" worktree add --detach "$trial/after" "$after"

php bin/dpe impact barryvdh/laravel-dompdf --change=drop-direct \
  --project="$trial/before" --after="$trial/after"
```

If you have Composer 2, compare the dependency path with:

```sh
composer --working-dir="$trial/before" --no-plugins --no-scripts \
  why --locked --tree barryvdh/laravel-dompdf
```

### Read the result

- **Manifest and lock.** The direct declaration and the locked `barryvdh/laravel-dompdf` package disappear. The change also removes `barryvdh/laravel-snappy` and updates two packages, including the underlying `dompdf/dompdf` engine.
- **Code to review.** DPE reports `review-needed` and highlights both the service provider in `app/Config/app.php:119` and the wrapper's facade in `app/Entities/Tools/PdfGenerator.php:22`. Follow those references in the before revision, then read how the PR handles them.
- **Tests to run.** DPE points to `tests/Entity/ExportTest.php` for review. Check the PR for test changes, then consider running the export tests and verifying one representative PDF export in an isolated app environment. The report's source references come from the before checkout. Runtime behaviour and test results require separate checks.

[Inspect the BookStack pull request](https://github.com/BookStackApp/BookStack/pull/4969).

## Try it on your own PR

1. Choose a PR that removes a direct production requirement. Prepare separate base and PR checkouts containing `composer.json` and `composer.lock`.
2. Run `php bin/dpe impact vendor/package --change=drop-direct --project=/path/to/base --after=/path/to/pr`. Use `--format=json` for all evidence and lockfile changes.
3. Review the remaining dependency paths, the lockfile changes and the report's code and tests. Check any provider, configuration or runtime steps your team normally verifies. Use the results to inform your review decision.

For [feedback](https://github.com/jun-ishibashi/dpe/issues), share which finding helped, which relevant reference the report missed, and what you did next. Include the DPE and PHP versions and a minimal redacted example when possible. Share public links or synthetic examples you have permission to post.
