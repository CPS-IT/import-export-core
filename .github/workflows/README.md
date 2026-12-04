# GitHub Actions workflows

This file lives in `.github/workflows/`, not in `.github/`: GitHub shows a
`README.md` in `.github/` on the repository start page instead of the root
`README.md`.

## Workflows

| Workflow | File | Jobs |
|----------|------|------|
| Tests | `tests.yml` | Unit tests with PHP 8.3 and 8.4, coverage report (uploaded to Codecov) |
| Code Quality | `code-quality.yml` | PHP-CS-Fixer, PHPStan, EditorConfig, configuration reference (`composer lint:docs`) |
| Composer Validation | `composer-validate.yml` | `composer validate`, normalized `composer.json` |
| Documentation and API reference | `api-reference.yml` | Builds the documentation with MkDocs (`mkdocs.yml`, strict: broken links fail) and the API reference with phpDocumentor (`phpdoc.dist.xml`); on `main` both are published with GitHub Pages, the API reference under `api/` |

## Triggers

* pushes to `main`, `feature/**` and `support/**`
* all pull requests

The documentation site and the API reference are built for pull requests and
deployed on pushes to `main` only. GitHub Pages must be enabled with the source "GitHub Actions".

## Required checks

Pull requests into `main` and `support/*` can only be merged when these jobs
pass: Validate composer.json, PHP-CS-Fixer, EditorConfig, PHPStan Static
Analysis, Unit Tests with PHP 8.3, Unit Tests with PHP 8.4. The coverage
report is not required, because it depends on the external Codecov service.

The same checks run locally with `composer lint`, `composer sca` and
`composer test:unit`.
