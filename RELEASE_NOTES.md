# v0.15.0-rc.2 — first prerelease

This candidate runs locally on PHP 8.2 and later. It includes two synthetic Composer/Laravel examples and a read-only CLI.

- Review direct, development, and transitive dependencies and their Composer provenance.
- Inspect PHP class references, supported Laravel middleware routes, Twig view candidates, and associated configuration and existing tests.
- Assess dropping a direct production requirement, including other locked require paths and replace/provide declarations.
- Compare supplied before/after Composer files and flag a stale or inconsistent lock.
- Use text output for review and JSON for all evidence.

The CLI and examples were checked with PHP 8.2 and 8.5. Reports were compared with dependency changes in public BookStack and Firefly III revisions. Application runtime behavior and test coverage remain unverified by DPE.

To get started, follow the [README](README.md). This is a prerelease with limited static coverage. Dependencies are never changed by DPE.
