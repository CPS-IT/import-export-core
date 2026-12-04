# Documentation

The documentation is published at
<https://cps-it.github.io/import-export-core/>, built from `main` (see
[Site](#site)). It describes the state of `main`, which may contain features
that are not released yet; see the `Unreleased` section in
[UPGRADE.md](../UPGRADE.md), if there is one, and the
[releases](https://github.com/CPS-IT/import-export-core/releases).

## Integrators

People who configure tasks and sets.

* [Configuration of tasks and sets](Configuration/README.md): file
  structure, tasks, sets, components, `disable`
* [Components](Configuration/Components/README.md): one page per component,
  by role, with options and examples
* [Configuration of components](Configuration/Components.md): options of
  every component (generated)
* [JSON schemas of the components](Configuration/Schemas.md): closed and
  base schema per component identifier, wrapping them in applications

## Developers

People who write components or use the library in an application.

* [README](../README.md): installation and usage
* [Architecture](Architecture.md): processing model and namespaces
* [UPGRADE](../UPGRADE.md): migration for breaking changes
* [Processing tasks](Developer/Processing.md): factories, processor, order
  of processing, result, events
* [Writing components](Developer/Components.md): interfaces, configuration,
  documenting options, dependencies, identifiers and short names, messages,
  tests
* [Conditions and expressions](Developer/Conditions.md)
* [Sources, targets and queue](Developer/Persistence.md), including files
  and DBAL
* [ID map, checkpoints and incremental mode](Developer/State.md)
* [Legacy components and deprecations](Developer/Legacy.md)
* [API reference](https://cps-it.github.io/import-export-core/api/), generated
  with phpDocumentor from `main` (`phpdoc.dist.xml`)

## Contributors

* [CONTRIBUTING](../CONTRIBUTING.md): development setup, branching model,
  workflow and releases
* [Architecture](Architecture.md)
* [Decisions](Decisions/): decision records, e.g.
  [1. Documentation](Decisions/0001-documentation.md)

The configuration reference is generated from the JSON schemas of the
components (options and examples) and their class docblocks (behaviour), see
[decision 1](Decisions/0001-documentation.md):

```bash
composer docs:reference   # write Components.md and the options on the component pages
composer lint:docs        # check that they are current; part of composer lint
```

## Site

The workflow `.github/workflows/api-reference.yml` builds the Markdown in
`Documentation/` with [MkDocs](https://www.mkdocs.org/) (`mkdocs.yml`,
pinned versions in `Build/MkDocs/requirements.txt`) and the API reference
with phpDocumentor. On `main`, both are deployed to GitHub Pages: the
documentation at the root of the site, the API reference under `api/`. Old
URLs of the API reference at the root are redirected to `api/`.

* Links between the pages are relative links to the `.md` files, as on
  GitHub; MkDocs turns them into links to the HTML pages.
* Links to files or directories outside `Documentation/` (e.g.
  `../UPGRADE.md`) and to directories without a page point to `main` on
  GitHub on the site (`Build/MkDocs/hooks.py`). They must point to files
  tracked by git in the repository.
* Nested lists are indented by two spaces, as on GitHub.
* A new page must be added to `nav` in `mkdocs.yml`.
* The build runs in strict mode, also for pull requests: a link or an anchor
  that does not exist, or a page missing from `nav`, fails it. Anchors of
  links to Markdown files outside `Documentation/` are checked against their
  headings, too.

To build the site locally (Python 3.11 or later):

```bash
python3 -m venv .build/venv
.build/venv/bin/pip install -r Build/MkDocs/requirements.txt
.build/venv/bin/mkdocs build    # writes .build/site
.build/venv/bin/mkdocs serve    # preview at http://127.0.0.1:8000/
```
