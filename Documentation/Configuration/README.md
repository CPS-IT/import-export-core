# Configuration of tasks and sets

An import or export is configured as tasks and sets. A task reads records
from one data source, processes them and writes them to one data target. A
set runs several tasks one after the other.

The options of the components are listed in
[Components.md](Components.md). [Components/](Components/README.md) has a
page per component with explanations and examples. The options are
described by [JSON schemas](Schemas.md), one per component identifier; the
reference is generated from them.

## File structure

```yaml
import:
  tasks:
    news:                     # task identifier
      label: News
      source: { ... }
      target: { ... }
  sets:
    all:                      # set identifier
      tasks: news, events
export:
  tasks: { ... }
  sets: { ... }
```

`YamlConfigurationLoader` keeps the `tasks` and `sets` of `import` and
`export`; other keys of the file are ignored.

Several files can be combined with `ConfigurationHandler::addConfiguration()`,
or all files of a directory, in alphabetical order, with
`YamlConfigurationProvider::loadFromDirectory()`. Later files change earlier
ones: maps are merged recursively, scalar values
and lists replace the earlier value. Component lists keyed by position
(`10`, `20`) are maps, so a later file can replace single components or add
new ones.
Lists without keys (`- class: ...`) are replaced as a whole.
`class` and `component` are synonyms: if a later file sets one of them (not
`null`) in a component, the other one is removed from the earlier component,
e.g. a later `source: {component: source.acme.csv@1}` replaces an earlier
`source: {class: ...}` instead of failing because both are set. Components
are `source`, `target` and the entries of the component lists of a task
(`preProcessors.10` etc.). Options named `class` or `component` in `config`,
and the `class` of a task, are merged like any other key.
A map whose keys are exactly `0` to `n-1` in this order (e.g. only `0: ...`)
counts as a list as well: in a later file it replaces the earlier value
instead of being merged into it, and an earlier value with such keys is
replaced by a later map. Use keys that do not start at `0` (`10`, `20`, ...)
for components that later files should change or extend.

## Task

| Key | Type | Description |
|---|---|---|
| `source` | component, required | data source |
| `target` | component, required | data target |
| `label`, `description` | string | shown by applications, e.g. in a backend module |
| `class` | string | class of the converted records, for applications that need it |
| `idMap` | map | `namespace` and `sourceIdField`, both strings, and optionally `targetIdField`; see [ID map](../Developer/State.md#id-map) |
| `initializers` | map of components | run once before the records are read |
| `filters` | map of components | decide whether a record is processed |
| `preProcessors` | map of components | change the record |
| `converters` | map of components | convert the record, e.g. into an object |
| `postProcessors` | map of components | change the converted record |
| `finishers` | map of components | run once after all records were written |

The components of a list run in the ascending order of their integer keys,
whatever the order in the configuration. A later file can therefore add a
component between existing ones, e.g. `15` between `10` and `20`. Components
with string keys (e.g. `last`, also `1.5`) run after those with integer keys,
in the order in which they appear in the configuration. Lists without keys
run in their order. To add a component in a later file, the existing list
must use keys that do not start at `0` (see above).

## Component

| Key | Type | Description |
|---|---|---|
| `class` | string | component identifier registered for the role (e.g. `processor.acme.prefix@1`), a short name registered for the role or a fully qualified class name. Without `class`, the default class of the role is used, if the application registered one. The identifiers of the components of the core are listed in [Components.md](Components.md), e.g. `processor.set-values@1`; they work if the application fills the registry from its container (see [Writing components](../Developer/Components.md#registering-with-an-attribute)). |
| `component` | string | synonym of `class`. Setting both is an error; `null`, `''` and `false` count as not set. |
| `config` | map | the options of the component, see [Components.md](Components.md). A missing `config` is passed as an empty map. |
| `identifier` | string | for components implementing `IdentifiableInterface` |

An option of `config` set to `~` (`null`), e.g. by a later file to remove
it, counts as not set; validators of the [JSON schemas](Schemas.md) drop it
before validating. Where `null` is a value, e.g. in `where` (`IS NULL`) or in
`values` of `SetValuesPreProcessor`, it keeps its meaning. A few options do
not accept `null` yet, see [Schemas.md](Schemas.md#options-set-to-null).

The configuration is validated when the task is created. An invalid
configuration raises an `InvalidConfigurationException` that names the task.

Example:

```yaml
import:
  tasks:
    pages:
      label: Pages
      idMap:
        namespace: pages
        sourceIdField: uid
      source:
        component: source.database@1
        config:
          connection: legacy
          table: pages
          cursorField: uid
      preProcessors:
        10:
          component: processor.target-id@1
          config:
            namespace: pages
            sourceIdField: uid
            targetIdField: uid
        20:
          component: processor.set-values@1
          config:
            values:
              doktype: 1
            disable:
              expression: "record['hidden'] == 1"
      target:
        component: target.database@1
        config:
          table: pages
          key: [uid]
          idField: uid
```

## Disabling components

Initializers, filters, pre-processors, converters, post-processors and
finishers accept the option `disable` in `config`. Data sources are never
disabled; data targets only if their class implements
`DisableableInterface`, which then decides itself.

| Value | Effect |
|---|---|
| `true`, `1`, `'1'` | always disabled |
| `{expression: "..."}` | disabled if the expression is true. Variables: `record` (the current record; empty for initializers and finishers) and `result` (read-only: `hasMessageWithId(id)`, `getMessageIds()`, `getInfo()`, `getRead()`, `getPersisted()`, `getSkipped()`) |
| `{if: {result: {hasMessage: '1234,5678'}}}` | disabled if the result contains a message with one of the IDs |

If both `if.result.hasMessage` and `expression` are given, the component is
disabled if one of them applies. Expressions use the
[Symfony ExpressionLanguage](https://symfony.com/doc/current/reference/formats/expression_language.html)
with the additional functions `upper`, `lower`, `trim`, `date` and
`strtotime`. A missing key (`record['missing']`) is null; use
`record['missing'] ?? 'default'` for a default. An invalid expression, or an
error while evaluating it, raises an `InvalidConfigurationException`. Ranges
(`1..10`) may have at most 10000 elements. Details:
[Conditions and expressions](../Developer/Conditions.md).

A disabled component is skipped for this record only; the record continues
with the next component.

## Set

| Key | Type | Description |
|---|---|---|
| `tasks` | list or comma-separated string, required | task identifiers of the same section (`import` or `export`), in order |
| `label`, `description` | string | shown by applications |

A set that names an undefined task raises an `InvalidConfigurationException`.
