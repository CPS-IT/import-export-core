# Upgrade notes

This file describes breaking changes and deprecations, and how to migrate.
Each section covers one version. Entries are added with the pull request that
introduces the change (see [CONTRIBUTING.md](CONTRIBUTING.md)).

Each entry contains:

* **Affects**: who has to act (implementations of an interface, callers of a
  class, configuration)
* **Change**: what changed
* **Migration**: what to do, with an example where useful

[CHANGELOG.md](CHANGELOG.md) lists all changes, including non-breaking ones.

## Unreleased

### `getTargetId()` and `isRejected()` identify records by position

Issue: [#232](https://github.com/CPS-IT/import-export-core/issues/232)

**Affects**: implementations of `Persistence\IdentifyingTargetInterface` and
`Persistence\ReportsRejectedRecordsInterface`; code that calls
`getTargetId()` or `isRejected()` itself; subclasses of
`DataTransferProcessor` that override or call `recordMapping()` or
`countAcceptedRecords()`.

**Change**: both methods get a second parameter `int $position`:

```php
public function getTargetId(array|object $record, int $position): string;
public function isRejected(array|object $record, int $position): bool;
```

`$position` is the 0-based index of the `persist()` call that received the
record, counting every call of `persist()`, also those that returned
`false`: for batch aware targets within the batch that was just flushed
(counted from the `flushBatch()` before it), for other targets since the
start of the transfer (the task), across batches.
Records skipped before `persist()` (filter, disabled target) are not
counted. `DataTransferProcessor` starts at 0 for each task, also after a
failed task.

Before, targets looked the record up by value, so equal records of one
batch, e.g. two new records after `processor.target-id@1` removed the ID
field, all got the target ID of the first one. `DataTargetDBAL` now
identifies written records by position; its exception 1794700024 means that
no record was written at the position in the current batch. A
`PartialBatchCompletableSourceInterface` source gets only the position of
the rejected one of two equal records, no longer both.

`DataTransferProcessor::recordMapping()` gets the position as new last
parameter `int $persistPosition` (after `$key`). The entries of the
`$accepted` parameter of `countAcceptedRecords()` and of its return value
get the position as fourth element.

**Migration**: add the parameter and remember what you wrote by position:
count the `persist()` calls, also those that return `false`, and reset the
counter after `flushBatch()` (batch aware targets) or after `persistAll()`
(other targets used for more than one task). Such a target that is not
batch aware also has to implement `FailureAwareInterface` and reset the
counter in `fail()`: after a failed task, `persistAll()` is not called, but
the processor starts the next task at 0. Keep the IDs of a flushed batch
until the next `persist()` call: the processor asks after `flushBatch()`.
A task run from a listener of another task, e.g. of `BatchProcessed`, must
not use the target instance of the outer task: its `persistAll()` would
reset the target's counter, while the processor continues the positions of
the outer task.

```php
// Before
public function getTargetId(array|object $record): string
{
    return array_search($record, $this->written, true);
}

// After (batch aware target)
public function persist(array|object $object, ?array $configuration = null): bool
{
    if ($this->flushed) {
        $this->idsByPosition = [];
        $this->position = 0;
        $this->flushed = false;
    }
    $position = $this->position++;
    // ... write the record ...
    $this->idsByPosition[$position] = $id;

    return true;
}

public function flushBatch(ResultInterface $result): void
{
    // ... commit ...
    $this->flushed = true;
}

public function getTargetId(array|object $record, int $position): string
{
    return $this->idsByPosition[$position]
        ?? throw new \LogicException('No record was written at this position.', 1700000001);
}
```

Callers of `getTargetId()` or `isRejected()` pass the position of the
`persist()` call as described above, e.g. `$target->getTargetId($record, 0)`
for the first record after `flushBatch()`.

## 0.10.0

### `DataSourceQueue`: items of rejected records are marked as failed

Issue: [#218](https://github.com/CPS-IT/import-export-core/issues/218)

**Affects**: tasks with `source.queue@1` and a batch aware target that
implements `ReportsRejectedRecordsInterface`; subclasses of
`DataSourceQueue` that override `completeBatch()`. Unchanged: runs with
records read in advance (`buildQueue()`) or passed with `withQueue()`, and
targets that are not batch aware. They get no batch completion, and the
items of rejected records are still finished by `complete()`.

**Change**: the items of records that the target rejected after
`flushBatch()` are marked as failed instead of finished. `DataSourceQueue`
implements the new `PartialBatchCompletableSourceInterface`:
`DataTransferProcessor` calls `completeBatchExcept()` with the positions of
the rejected records in the batch instead of `completeBatch()` for such
batches. Items of records skipped by a filter, by a disabled target or
because `persist()` returned `false` (e.g. duplicates in a queue-to-queue
task) are still marked as finished. Other implementations of
`BatchCompletableSourceInterface` still get `completeBatch()`.

**Migration**: to process the failed items again, enqueue their records
again with `$requeue = true`, as for the items of a failed task. A subclass
of `DataSourceQueue` that overrides `completeBatch()` because it returns
records differently overrides `completeBatchExcept()` as well; the
`completeBatch()` of `DataSourceQueue` calls `completeBatchExcept()` with no
positions. A subclass of `DataTransferProcessor` that reimplements
`processBatch()` or `countAcceptedRecords()` without calling the parent
collects no positions; its sources get `completeBatch()` as before.

### `processor.lookup@1`, `processor.relation-list@1`: values follow the column type

Issue: [#226](https://github.com/CPS-IT/import-export-core/issues/226)

**Affects**: configurations of `processor.lookup@1` and
`processor.relation-list@1` that compare a string, text, enum, binary or
blob column with values of digits, on MySQL or MariaDB.

**Change**: the condition values are passed with the type of their column,
read from the database schema. For a string, text, enum, binary or blob
column, a value such as `'42'` or `42` is passed as string, so it matches
`'42'` only, no longer `'042'` or `' 42'`. For an integer column, a string of digits without leading
zeros is passed as integer, as before. If the schema cannot be read (e.g. for
`schema.table` on MySQL, MariaDB or SQLite), the previous rule applies and
the pre-processor reports a notice (1794700043 or 1794700044).

**Migration**: none, unless a lookup relied on the numeric comparison of a
string column; then store the values in the same form, or compare with an
integer column.

## 0.8.3

### `DataTargetCSV`: values that cannot be encoded throw a `PersistenceException`

Issue: [#152](https://github.com/CPS-IT/import-export-core/issues/152)

**Affects**: code that calls `DataTargetCSV::persist()` and catches
`\JsonException`.

**Change**: a value that cannot be encoded as JSON, e.g. an array with a
string that is not valid UTF-8, throws a `PersistenceException` with code
1795200704 (`DataTargetCSV::ERROR_ENCODING_FAILED`) instead of the
`\JsonException`. The `\JsonException` is the previous exception.
`DataTransferProcessor` handles both the same way; tasks run as before.

**Migration**: catch `PersistenceException` instead of `\JsonException`,
or use `getPrevious()`.

### `XMLMapperPreProcessor`: rule maps apply to `0` and `'0'`

Issue: [#152](https://github.com/CPS-IT/import-export-core/issues/152)

**Affects**: configurations of `processor.xml-mapper@1` with a map of rules
for a field that can hold `0`, `0.0` or `'0'`.

**Change**: a map of rules applies to a field that is set and not `false`,
`''` or `[]`. Before, it did not apply to fields that are empty in the
sense of PHP's `empty()`, which includes `0` and `'0'`. Such a field is now
wrapped as `{@value: 0}` and gets the markers of the map, e.g. `@mapTo`,
like every other number.

**Migration**: none in most cases; the XML of such records now has the
element name and markers of the map. If the old output is needed, set the
field to `''` or remove it before the pre-processor, e.g. with
`processor.value-rules@1`.

## 0.8.2

### Custom sources that claim records: implement `NonResumableSourceInterface`

Issue: [#209](https://github.com/CPS-IT/import-export-core/issues/209)

**Affects**: custom data sources that return other records in each run,
e.g. sources that claim records of a queue or mark them as done, used with a
checkpoint store.

**Change**: `DataTransferProcessor` saves and uses no checkpoint for tasks
whose source implements the new marker interface
`Persistence\NonResumableSourceInterface`. Before, only `DataSourceQueue` was
excluded. `DataSourceQueue` implements the interface; its behaviour does not
change.

**Migration**: such sources should implement the interface. Otherwise, the
next run after a failed run skips as many records as the failed run
processed, although they are new records, and a source that marks its
records as done marks them as finished without writing them.

```php
use CPSIT\ImportExportCore\Persistence\DataSourceInterface;
use CPSIT\ImportExportCore\Persistence\NonResumableSourceInterface;

class MyQueueSource implements DataSourceInterface, NonResumableSourceInterface
{
    // ...
}
```

### `DataTargetQueue` is batch aware

Issue: [#200](https://github.com/CPS-IT/import-export-core/issues/200)

**Affects**: tasks with `DataTargetQueue` (`target.queue@1`) run with a
checkpoint store, and subclasses of `DataTargetQueue`.

**Change**: `DataTargetQueue` implements `Persistence\BatchAwareInterface`
with a `flushBatch()` that does nothing, since each record is written in
`persist()`. In a queue-to-queue task, a failure in a later batch no longer
marks the items of earlier batches as failed: they are finished after each
batch. Records read in advance with `buildQueue()` get no `completeBatch()`;
if such a task fails, all items read are still marked as failed. With a checkpoint store, tasks writing into a queue now save a
checkpoint after each batch, and the next run after a failure continues
after the last written batch instead of starting from the beginning (tasks
whose source implements `Persistence\NonResumableSourceInterface`, such as
`DataSourceQueue`, still get no checkpoint).

**Migration**: initializers of such tasks that reset the queue or other state
must not do so when the run resumes (`TaskContext::isResumed()`). With a
checkpoint store, a source writing into a queue must return the same records
in the same order in the next run; a source that returns other records in
each run should opt out of checkpoints with `Persistence\NonResumableSourceInterface`
(see above). Subclasses
of `DataTargetQueue` that declare a `flushBatch()` method must use the
signature `flushBatch(ResultInterface $result): void`. Custom queue
repositories used with `DataTargetQueue` must write each record in
`enqueue()`; a repository that buffers writes would otherwise report
batches as written too early.

## 0.8.0

### `fail()` is not called on a target or source that committed

Issue: [#166](https://github.com/CPS-IT/import-export-core/issues/166)

**Affects**: data targets and sources implementing
`Persistence\FailureAwareInterface`, and subclasses of
`DataTransferProcessor` that override `notifyFailure()` or `run()`.

**Change**: `DataTransferProcessor` calls `fail()` only on a component that
did not commit yet. The target committed once `persistAll()` (or
`persistEmptyRun()`) returned, the source once `complete()` returned. If a
finisher throws, neither target nor source gets `fail()`; only the exception
of the finisher is passed on (and the checkpoint is cleared, as since 0.7.2).
If `complete()` throws, only the source gets `fail()`. Before, both got
`fail()` in these cases. `notifyFailure()` has two new optional parameters
(`$targetCommitted`, `$sourceCommitted`), and the part of `run()` up to
`complete()` moved to the new method `transfer()`.

**Migration**: targets and sources that relied on `fail()` after
`persistAll()` or `complete()`, e.g. to react to a failed finisher, have to
do this elsewhere, e.g. in a finisher or a listener. Implementations that
only act on what is still open, such as `DataTargetDBAL` and
`DataSourceQueue`, need no change.

Subclasses that override `notifyFailure()` have to add the new parameters to
their signature: an override with the old signature (three parameters) is
incompatible and causes a fatal error when the class is loaded.

`notifyFailure()` is now called in `run()`, no longer in `process()`.
Subclasses that replace `run()` without calling the parent no longer get
`notifyFailure()` called. Either call `transfer()` for the part up to
`complete()`, or catch exceptions yourself and call `notifyFailure()` with
the commit flags:

```php
protected function run(TransferTaskInterface $task, DataTargetInterface $target, ResultInterface $result): ResultInterface
{
    $targetCommitted = false;
    $sourceCommitted = false;
    try {
        [$key, $context, $recordCount] = $this->transfer($task, $target, $result, $targetCommitted, $sourceCommitted);
    } catch (\Throwable $error) {
        $this->notifyFailure($task, $error, $result, $targetCommitted, $sourceCommitted);

        throw $error;
    }
    // finishers, checkpoint, events
}
```

### A legacy finisher returning `false` fails the task

Issue: [#168](https://github.com/CPS-IT/import-export-core/issues/168)

**Affects**: finishers implementing the deprecated
`Component\Finisher\FinisherInterface` whose `process()` returns `false`.

**Change**: `LegacyFinisherAdapter` throws an
`Exception\LegacyFinisherFailedException`
(`LegacyFinisherFailedException::CODE`, 1794800004) if `process()` returns
`false`. The task fails as if the finisher had thrown: the finishers after it
do not run, the checkpoint is cleared, `TaskFinished` is not dispatched and
the exception is passed on to the caller. Before, the bool was ignored and
the task succeeded. Messages logged by a finisher are now added to the
result also if it fails.

**Migration**: return `true` from finishers that should not fail the task,
e.g. if `false` only meant "nothing to do". Better, migrate the finisher to
`Pipeline\FinisherInterface` (see `Documentation/Developer/Legacy.md`) and
throw an exception to fail the task:

```php
// before
public function process(array $configuration, array &$records, array|object &$result): bool
{
    return $this->notify();
}

// now: false fails the task; return true if it should not
public function process(array $configuration, array &$records, array|object &$result): bool
{
    $this->notify();

    return true;
}
```

### `ComponentRegistry::register()` no longer overwrites a name

Issue: [#132](https://github.com/CPS-IT/import-export-core/issues/132)

**Affects**: applications that call `ComponentRegistry::register()` more
than once with the same role and name, e.g. to override a component.

**Change**: `register()` throws an `InvalidArgumentException`
(`ComponentRegistry::DUPLICATE_NAME_EXCEPTION_CODE`, 1794230042) if the name
is already registered for the role with another class. Before, the second
call replaced the class silently. Registering the same class again still
does nothing.

**Migration**: use `replace()` to override a registered name on purpose. The
class only has to implement the role's interface:

```php
// before
$registry->register(DataTargetInterface::class, 'database', MyDatabaseTarget::class);

// now
$registry->replace(DataTargetInterface::class, 'database', MyDatabaseTarget::class);
```

### Names that look like component identifiers must be valid

Issue: [#132](https://github.com/CPS-IT/import-export-core/issues/132)

**Affects**: applications that register short names, or configurations that
use values, which contain `@` or start with a role prefix and a dot
(`initializer.`, `source.`, `filter.`, `processor.`, `converter.`,
`post-processor.`, `target.`, `finisher.`), e.g. `processor.mapping`.

**Change**: such names are read as component identifiers
(`<role>.<name>@<major>` or `<role>.<vendor>.<name>@<major>`).
`register()` throws an `InvalidArgumentException` if the name is not a valid
identifier (1794230041) or if its role prefix does not match the interface
(1794230043). Identifiers can only be registered for the interfaces of
`ComponentRole`, not for the deprecated interfaces in `Component\`.
Resolving such a value that is not registered for the role throws an
`InvalidConfigurationException` with the codes 1794230045 (not registered,
lists the identifiers of the role), 1794230046 (registered for another role)
or 1794230047 (invalid identifier) instead of 1794230004 (class does not
exist).

**Migration**: rename short names in this form, e.g. `processor.mapping` to
`mapping` or to a valid identifier such as `processor.acme.mapping@1`.
Update code that checks for the exception code 1794230004 in these cases.

### `component` is a synonym of `class` in component configurations

Issue: [#132](https://github.com/CPS-IT/import-export-core/issues/132)

**Affects**: component configurations that contain a key `component` next to
`class`, `config` and `identifier`. Before, the key was ignored.

**Change**: `ComponentFactory` reads `component` like `class`. Setting both
throws an `InvalidConfigurationException`
(`ComponentFactory::CLASS_AND_COMPONENT_EXCEPTION_CODE`, 1794230049). The
key `class` on the level of a task (class of the converted records) is not
affected. `null`, `''` and `false` count as not set. When configuration files
are merged, a later `class` or `component` (not `null`) in a component
(`source`, `target` or an entry of a component list of a task) removes the
other key from the earlier component. Options in `config` and the `class` of
a task are merged as before.

**Migration**: remove keys `component` that are not meant as the component
of the configuration.

### `DataTargetDBAL` implements `DisableableInterface` and `LoggingInterface`

Issue: [#132](https://github.com/CPS-IT/import-export-core/issues/132)

**Affects**: subclasses of `Dbal\DataTargetDBAL`.

**Change**: for the new option `mode: update-only`, `DataTargetDBAL`
implements `Component\DisableableInterface` and `LoggingInterface`, and uses
`LoggingTrait`. Configurations of the target itself are not affected; in
mode `upsert` (the default), `isDisabled()` returns false and no messages are
logged. For subclasses:

* `LoggingTrait` adds the public methods `getErrorCodes()`,
  `getNoticeCodes()`, `logError()`, `logNotice()`, `logMessage()`,
  `renderTitle()`, `setMessageContainer()`, `addMessages()`, `getMessages()`,
  `getAndPurgeMessages()` and `hasMessageWithId()`, the protected methods
  `getMessageContainer()` and `renderDescription()`, and the protected
  property `$messageContainer`. A subclass that declares one of them with
  another signature or visibility causes a fatal error.
* `DataTransferProcessor` now calls `isDisabled()` of the target for every
  record, also for subclasses. A subclass that implemented
  `DisableableInterface` before keeps its own `isDisabled()`; a subclass
  that has a method `isDisabled()` without implementing the interface now
  has it called by the processor. If the signature of that method does not
  match `DisableableInterface::isDisabled()`, the class fails with a fatal
  error when it is loaded, not only when the method is called.
* A subclass that overrides `isDisabled()` replaces the skip of records
  without target ID or row in mode `update-only`.
* `mode` and `targetIdField` are reserved option keys:
  `parent::isConfigurationValid()` rejects values other than `upsert` and
  `update-only` for `mode`, and `targetIdField` outside of mode
  `update-only`.

**Migration**:

* Remove members from the subclass that duplicate those of `LoggingTrait`,
  or give them the same signature and visibility. A subclass that already
  uses `LoggingTrait` can keep doing so.
* Check that an existing method `isDisabled()` of the subclass is meant to
  be called by the processor for each record, or rename it.
* In an override of `isDisabled()`, call the parent method:

  ```php
  public function isDisabled(array $configuration, array $record = [], ?ResultInterface $result = null): bool
  {
      return parent::isDisabled($configuration, $record, $result)
          || $this->isDisabledByMe($configuration, $record);
  }
  ```

* A subclass with its own options `mode` or `targetIdField` renames them, or
  removes them from the configuration before calling
  `parent::isConfigurationValid()`. A subclass that already implements
  `mode: update-only` and `targetIdField` can remove its implementation and
  use the options of `DataTargetDBAL`.

### `symfony/expression-language` 6.2 or newer

Issue: [#153](https://github.com/CPS-IT/import-export-core/issues/153)

**Affects**: installations with `symfony/expression-language` 6.0 or 6.1.

**Change**: the core requires `symfony/expression-language`
`^6.2 || ^7.2 || ^8.0` instead of `^6.0 || ^7.2 || ^8.0`. The operator `??`,
which the documentation uses for default values, was added in 6.2. With 6.0
and 6.1, expressions with `??` fail with a syntax error.

**Migration**: update the package, e.g.
`composer update symfony/expression-language`. If another package holds it
at 6.0 or 6.1, update that package first.

### `symfony/dependency-injection` is required

Issue: [#133](https://github.com/CPS-IT/import-export-core/issues/133)

**Affects**: consuming applications whose dependencies conflict with
`symfony/dependency-injection` 7 (from 7.2) or 8.

**Change**: the library requires `symfony/dependency-injection`
`^7.2 || ^8.0`. The components of the core declare their identifiers with
`#[AsComponent]`; `ComponentPass` registers them in the `ComponentRegistry`
when a Symfony container is built. `ComponentRegistry` keeps working
without a container.

**Migration**: nothing to change for code that creates the registry with
`new ComponentRegistry()`. To use the identifiers of the core, build the
registry with a container: `ContainerFactory::create()`, or
`CoreServices::configure()` or `CoreComponentTagPass` and `ComponentPass`
in an own Symfony container (see
[Writing components](Documentation/Developer/Components.md#registering-with-an-attribute)).
`CoreServices` registers placeholders for `IdMapInterface` and
`QueueRepositoryInterface` that throw when they are used; register the
implementations the application uses.

### Records that the target did not write count as skipped

Issue: [#144](https://github.com/CPS-IT/import-export-core/issues/144)

**Affects**: implementations of `Persistence\DataTargetInterface` whose
`persist()` returns `false`, subclasses of `Dbal\DataTargetDBAL` that use the
return value of `persist()`, and applications or conditions that read
`getPersisted()`, `getSkipped()` or the collected records of the result.

**Change**: `DataTransferProcessor` now evaluates the return value of
`persist()`. If it is `false`, the record was not written: it is counted as
skipped instead of persisted, it is not collected in the result
(`toArray()`), and it gets no ID mapping (`getTargetId()` is not called for
it). Any other return value, including `true`, `null` and no return value,
counts the record as persisted, as before. In detail:

* `DataTargetQueue`: a record already in the queue (without `allowUpdate`)
  was counted as persisted and collected; it is now counted as skipped and
  not collected.
* `DataTargetDBAL::persist()` returned `false` for a record that updated a
  row; it now returns `true` for inserts and updates. It returns `false` only
  for records it did not write in mode `update-only` (no target ID, or no
  row with the target ID). Such a record, whose target ID was changed by a
  converter or post-processor, made a task with `idMap` fail with the
  `LogicException` 1794700024; it is now counted as skipped and gets no ID
  mapping.
* A target of another package whose `persist()` returns `false` with another
  meaning (e.g. "updated, not inserted", as `DataTargetDBAL` did) now has
  these records counted as skipped, not collected and not mapped.
* `TransferStatistics::getSkipped()` includes the records the target did not
  write, in addition to records rejected by filters and records for which a
  disabled target was skipped.

**Migration**:

* In targets, return `false` from `persist()` only if the record was not
  written; return `true` (or nothing) otherwise. A target that buffers
  records has to decide in `persist()` whether a record will be written:
  the processor reads the return value there, not at `flushBatch()` or
  `persistAll()`, and asks for the target IDs of all other records of the
  batch after `flushBatch()`.
* Code that used the return value of `DataTargetDBAL::persist()` to tell
  inserts from updates cannot do so anymore; compare the target ID with the
  ID mapping of an earlier run instead, or look up the row before.
* Conditions, finishers and reports that counted queue duplicates through
  `getPersisted()` or the collected records find them in `getSkipped()` now.

### `StringToTimePreProcessor` keeps the timestamp 0

**Affects**: configurations with `StringToTimePreProcessor` whose input can
be a date that converts to the timestamp 0 (`1970-01-01 00:00:00 UTC`, or the
same moment in the effective time zone).

**Change**: such a date gives `0` instead of `null`. Values that cannot be
parsed, non-strings and missing fields still become `null`. Later components
that treat `null` as empty see a value now; for example the `ValueRules` rules
`default` and `fallback` and the condition `empty` no longer apply to the
field, because `0` is not empty there.

**Migration**: none if the epoch does not occur in the data. To keep the old
behaviour of later rules, remove the field when it is `0`, with a
`ValueRulesPreProcessor` after the conversion:

```yaml
rules:
  - rule: remove
    fields: [birthDate]
    when: { field: birthDate, equals: 0 }
```

### `DataSourceCSV` with `strict` fails for duplicate column names

Issue: [#169](https://github.com/CPS-IT/import-export-core/issues/169)

**Affects**: tasks with `DataSourceCSV` (`source.csv@1`) and `strict: true`
whose header row has duplicate column names, e.g. two empty column titles.

**Change**: such a task ends with a `ParseException`
(`DataSourceCSV::ERROR_DUPLICATE_COLUMNS`, 1795200505) before the first
record is read. Before, only the last column of each name was used and
warning 1795200504 was reported. Without `strict` nothing changes. A header
row that is skipped (`fields` with `header: true`) is not checked.

**Migration**: give the columns unique names in the file, or name them with
`fields` and `header: true`. To keep the previous behaviour, remove
`strict: true`; rows with a wrong number of values are then skipped and
reported as error 1795200501 as well.

### `ImplodeArrayPreProcessor` drops nested arrays

Issue: [#170](https://github.com/CPS-IT/import-export-core/issues/170)

**Affects**: tasks with `ImplodeArrayPreProcessor`
(`processor.implode-array@1`) whose fields hold nested arrays, and
configurations or targets that rely on the text `Array` in the joined
string.

**Change**: nested arrays are dropped and only the other values are joined.
`['a', ['b'], 'c']` becomes `a,c`; before it became `a,Array,c`. A field
that holds only nested arrays becomes `''`. Warning 1796169600 is still
logged with the field name; its text is now `Field "<field>" holds a nested
array, which is dropped. Only the other values are joined.`

**Migration**: none needed if the text `Array` was not wanted. To keep the
values of a nested array, flatten the field before this pre-processor, e.g.
with a pre-processor of the application. Code that compares the text of
message 1796169600 has to be updated; compare its ID instead.

### `RelationListPreProcessor` rejects a `where` condition on `localField`

Issue: [#171](https://github.com/CPS-IT/import-export-core/issues/171)

**Affects**: tasks with `RelationListPreProcessor`
(`processor.relation-list@1`) whose `where` has a condition on the column
of `localField` (default `uid_local`, compared case-insensitively), and
code that uses `RelationListPreProcessor::WARNING_LOCAL_FIELD_CONDITION`.

**Change**: such a configuration is not valid. The task fails when it is
created with an `InvalidConfigurationException` (1451659793). Before, the
condition was ignored, since `localField` is compared with the ID of the
record, and reported as warning 1794700031. The warning and its constant
are removed.

**Migration**: remove the condition on `localField` from `where`; it had no
effect. To restrict the rows by the record, use `idField` and `localField`.
Remove conditions that check for message 1794700031, e.g.
`hasMessage: '1794700031'`.

### Failed queue tasks release the items they did not read

Issue: [#172](https://github.com/CPS-IT/import-export-core/issues/172)

**Affects**: applications that process `DataSourceQueue` tasks and rely on
the status of the queue items after a failed run, applications that register
their own queue repository in a container, and implementations of
`QueueRepositoryInterface` of other packages.

**Change**: before, `DataSourceQueue::fail()` marked all items claimed in
the run and not finished as failed, including items not read yet and items
of batches a batch aware target had already written. Now:

* After each batch that a batch aware target wrote (e.g. `DataTargetDBAL`),
  the processor calls the new
  `Persistence\BatchCompletableSourceInterface::completeBatch()`, and
  `DataSourceQueue` marks the items of that batch as finished.
* `fail()` marks only the items read and not finished as failed: the batch
  that failed, or all items read in the run if the target is not batch
  aware.
* Items claimed but not read yet are released (set back to new, without
  claim token) and are claimed by the next run. This needs a repository
  implementing the new `Queue\ClaimReleasingQueueRepositoryInterface`
  (`releaseClaimed($item)`); `InMemoryQueueRepository` and
  `DbalQueueRepository` implement it. With other repositories, these items
  are marked as failed as before.

`completeBatch()` is not called for records read in advance with
`buildQueue()` or passed with `withQueue()`, nor in runs that skip records
for a checkpoint; then all items read are marked as failed as before.
`QueueRepositoryInterface` and `ClaimAwareQueueRepositoryInterface` are
unchanged. The protected property `DataSourceQueue::$claimed` keeps its
meaning (claimed items not finished yet). Only items claimed by
`getRecords()` of `DataSourceQueue` are released; a subclass that claims
items in its own `getRecords()` and adds them to `$claimed` keeps the
behaviour of 0.7: its items are marked as failed. Such a subclass gets
`completeBatch()` too, which marks the first claimed items as finished, one
per record of the batch; it must yield one record per claimed item, in the
order of `$claimed`, or override `completeBatch()`.

**Migration**:

* No action is needed to get the new behaviour with the repositories of the
  core. Items that a run did not read are no longer marked as failed, so
  they do not have to be enqueued again with `requeue`.
* Repositories of other packages can implement
  `ClaimReleasingQueueRepositoryInterface` to release items: set the item
  back to new and remove its claim token only while it is in processing with
  the claim token of the given item, and return whether it was changed.
* Sources of other packages can implement `BatchCompletableSourceInterface`
  to learn which records a batch aware target wrote.
* Containers built with `CoreServices` alias
  `ClaimReleasingQueueRepositoryInterface` to the placeholder
  `UnconfiguredQueueRepository`. An application that aliases
  `QueueRepositoryInterface` to its own repository should alias this
  interface to it as well.

## 0.7.1

### Allowed hosts of `HttpResourceLoader` include the port

**Affects**: applications that create `HttpResourceLoader` with a list of
allowed hosts and load URLs, or follow redirects, with a port other than the
default port of the scheme.

**Change**: `HttpResourceLoader` checks the port of the URL and of each
redirect target. An entry without port, e.g. `data.example.org` or
`*.example.com`, allows only the default port of the scheme (80 for `http`,
443 for `https`). Before, these entries allowed any port. URLs with another
port throw a `MissingResourceException`
(`HttpResourceLoader::ERROR_HOST_NOT_ALLOWED`). Without a list (`null`), all
hosts and ports are still allowed.

**Migration**: add an entry with the port for each host that is requested on
another port:

```php
// before: allowed https://data.example.org:8443/ as well
new HttpResourceLoader($client, $requestFactory, ['data.example.org']);

// now
new HttpResourceLoader($client, $requestFactory, ['data.example.org', 'data.example.org:8443']);
```

IPv6 addresses with a port are written in brackets, e.g. `[2001:db8::1]:8443`.

## 0.7.0

### Failed tasks tell the target before the source

Issue: [#109](https://github.com/CPS-IT/import-export-core/issues/109)

**Affects**: sources and targets implementing
`Persistence\FailureAwareInterface` that depend on the order in which
`fail()` is called.

**Change**: if a task fails, `DataTransferProcessor` calls `fail()` first on
the target, then on the source. Before, the source was told first. The new
order matches the order of `persistAll()` and `complete()`: the target rolls
back its transaction before the source updates its own state, e.g. queue
items on the same connection.

**Migration**: a source whose `fail()` expects the target to be still
unchanged, or a target whose `fail()` relies on the source having been told
first, has to handle this itself. No action is needed for `DataSourceQueue`
and `DataTargetDBAL`.

### Queue items released during a run stay new

Issues: [#109](https://github.com/CPS-IT/import-export-core/issues/109),
[#115](https://github.com/CPS-IT/import-export-core/issues/115)

**Affects**: applications that call `release()` or `enqueue()` with
`$requeue = true` while a task with `DataSourceQueue` is running.

**Change**: with `InMemoryQueueRepository` and `DbalQueueRepository`,
`DataSourceQueue` marks items as finished or failed only while they are
still claimed by the run (`completeClaimed()`, `failClaimed()`). Items
released or requeued during the run are no longer marked as finished or
failed by that run; they stay new and are processed again.

**Migration**: none, unless the application relies on such items being
finished by the running task.

### ID map keys are compared byte by byte on MySQL and MariaDB

Issue: [#116](https://github.com/CPS-IT/import-export-core/issues/116)

**Affects**: applications using `Dbal\State\DbalIdMap` on MySQL or MariaDB,
and applications that create the table with their own schema tools.

**Change**: `DbalIdMap::getTables()` gives the columns `namespace` and
`source_id` a binary collation, so `ABC`, `abc` and `abc ` are different
keys, as they are on PostgreSQL and SQLite:

| Server | Collation |
|---|---|
| MySQL 8.0.17 and later | `utf8mb4_0900_bin` |
| MariaDB | `utf8mb4_nopad_bin` |
| MySQL 5.7 | `utf8mb4_bin` (trailing spaces are still ignored) |

Before, the columns had the default collation of the database (e.g.
`utf8mb4_unicode_ci`), and source IDs that differ only in case or in trailing
spaces shared one mapping.

**Migration**: `SchemaInstaller` does not change existing columns, so an
existing table keeps its collation. Change the columns once. On MySQL 8.0.17
or later:

```sql
ALTER TABLE import_export_id_map
    MODIFY namespace VARCHAR(255) COLLATE utf8mb4_0900_bin NOT NULL DEFAULT '',
    MODIFY source_id VARCHAR(255) COLLATE utf8mb4_0900_bin NOT NULL DEFAULT '';
```

On MariaDB, use `utf8mb4_nopad_bin` instead. On MySQL 5.7, use `utf8mb4_bin`
(trailing spaces are still ignored there):

```sql
ALTER TABLE import_export_id_map
    MODIFY namespace VARCHAR(255) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
    MODIFY source_id VARCHAR(255) COLLATE utf8mb4_bin NOT NULL DEFAULT '';
```

The statement rebuilds the table, so run it while no import runs. For a
table with another name, Doctrine's comparator returns an equivalent
statement (`CHANGE ... COLLATE ...`):

```php
$schemaManager = $connection->createSchemaManager();
$diff = $schemaManager->createComparator()->compareTables(
    $schemaManager->introspectTable('import_export_id_map'),
    $idMap->getTables()[0]
);
$statements = $connection->getDatabasePlatform()->getAlterTableSQL($diff);
```

The change cannot fail on existing rows, since the binary collation only
separates keys. Mappings that were merged before (one row for `ABC` and
`abc`) are not split: the row keeps the source ID it was created with and the
target ID written last, and the other source ID gets its own mapping in the
next run. Check the targets of namespaces whose source IDs may differ only
in case. Tables created with own schema tools need the collation in their
definition. PostgreSQL and SQLite are not affected.

## 0.6.0

### Components of a task are sorted by their keys

Issue: [#81](https://github.com/CPS-IT/import-export-core/issues/81)

**Affects**: task configurations whose component lists (`filters`,
`initializers`, `preProcessors`, `converters`, `postProcessors`, `finishers`)
have integer keys that are not in ascending order, including keys that a later
configuration file adds between existing ones.

**Change**: `TransferTaskFactory` sorts the components of a list by their
integer keys in ascending order. Components with string keys (e.g. `last` or
`1.5`) follow in the order in which they appear in the configuration. Lists
without keys (`- class: ...`) keep their order. Before, components ran in the
order of the merged configuration, and a component added under a new key ran
last.

Note that `ConfigurationHandler` treats a component map whose keys are
exactly `0` to `n-1` (e.g. only `0: ...`) as a list: a later file with such a
map replaces the earlier one instead of merging into it, and a later map does
not merge into an earlier list either.

**Migration**: check lists with unordered keys and change the keys so that
they reflect the intended order. Use keys that do not start at `0` (`10`,
`20`, ...), so that later files can add components in between:

```yaml
preProcessors:
  10:
    class: ...   # runs first
  20:
    class: ...   # runs second, also if it appears first in the file
```

### `DataTargetDBAL` without `quoteColumns()` and `types()`

Issue: [#98](https://github.com/CPS-IT/import-export-core/issues/98)

**Affects**: subclasses of `Dbal\DataTargetDBAL` that call or override the
protected methods `quoteColumns()` or `types()`.

**Change**: the methods are removed. Rows are written with a query builder
that quotes the column names and sets the parameter types itself.

**Migration**: drop the overrides, or move the code into the subclass
(quote names with `Connection::quoteSingleIdentifier()`, pass
`Doctrine\DBAL\ParameterType` values as types).

### Failed tasks roll back `DataTargetDBAL` and fail queue items

Issue: [#102](https://github.com/CPS-IT/import-export-core/issues/102)

**Affects**: applications that handle a failed task with `DataTargetDBAL`
or `DataSourceQueue` themselves.

**Change**: if a task fails, `DataTransferProcessor` calls `fail()` on its
source and target (`Persistence\FailureAwareInterface`) before it passes
the exception on. An exception thrown by `fail()` is only reported in the
result (`DataTransferProcessor::ERROR_FAIL_THREW`); callers that do not
inspect the result do not see it. `DataTargetDBAL` rolls back the open
transaction of the current batch. `DataSourceQueue` marks all items claimed
in the run as failed; before, they stayed in processing until `release()`
was called.
This includes items the task has not read yet and items of batches that a
batch aware target already committed before the failure.

**Migration**: do not roll back the target connection after a failed task;
the transaction is no longer active, and `rollBack()` throws. To process
failed queue items again, enqueue their data again with `$requeue = true`
instead of calling `release()`. Targets that write the records of a queue
should be idempotent (e.g. `DataTargetDBAL` with `key`), since items of
committed batches are processed again.

## 0.5.0

### File components accept only their file types

**Affects**: tasks whose `file` of `DataSourceCSV`, `DataTargetCSV` or
`DataSourceXML` has another extension than `csv`, `tsv`, `txt` (CSV) or
`xml` (XML); configurations with executable file names in `file`.

**Change**: such files throw an `InvalidConfigurationException`
(`FileTypePolicy::ERROR_NOT_ALLOWED`). `PathResolver` rejects executable file
names, e.g. `a.php` or `a.php.csv`.

**Migration**: rename the files, or pass the types as constructor argument:
`new DataSourceCSV($loader, new FileTypePolicy(['csv', 'dat']))`.

### `DataTargetCSV` replaces the file also without records

Issue: [#93](https://github.com/CPS-IT/import-export-core/issues/93)

**Affects**: tasks with `DataTargetCSV` that read or write no records.

**Change**: the file is replaced with an empty one (only the header row with
`fields`, the byte order mark with `bom`) instead of keeping the file of the
previous run. The processor calls `persistEmptyRun()` of targets that
implement `Persistence\EmptyRunAwareInterface` if the source returned no
records.

**Migration**: none, unless a later step relied on the old file being kept.

## 0.4.0

### Expressions: read-only `result`, errors and ranges

Issue: [#86](https://github.com/CPS-IT/import-export-core/issues/86)

**Affects**: `disable` expressions that use `result`; callers of
`ExpressionEvaluator` that catch exceptions of the Symfony ExpressionLanguage;
expressions with ranges of more than 10000 elements.

**Change**:

* `ConditionEvaluator` passes `result` as `Condition\ResultView`, which
  provides `hasMessageWithId($id)`, `getMessageIds()`, `getInfo()` (scalar
  values only), `getRead()`, `getPersisted()` and `getSkipped()`. Methods that
  change the result, and `getStatistics()` and `getMessages()`, are not
  available.
* Errors while evaluating an expression raise an
  `InvalidConfigurationException` with the code
  `ExpressionEvaluator::ERROR_EVALUATION_FAILED`; the original exception is
  the previous one.
* Ranges with more than 10000 elements raise an
  `InvalidConfigurationException` (`ERROR_RANGE_TOO_LARGE`).

**Migration**:

| Before | After |
|---|---|
| `result.getStatistics().getRead()` | `result.getRead()` |
| `result.getMessages()` | `result.getMessageIds()` |

For larger ranges, create the evaluator with
`new ExpressionEvaluator(maximumRangeSize: 50000)`.

## 0.2.0

### Component interfaces: `isDisabled()` accepts `ResultInterface`

Issue: [#22](https://github.com/CPS-IT/import-export-core/issues/22)

**Affects:** implementations of `InitializerInterface`,
`PreProcessorInterface`, `ConverterInterface`, `PostProcessorInterface` and
`FinisherInterface`.

**Change:** the third parameter of `isDisabled()` is typed
`?ResultInterface` instead of `?TaskResult`. `TaskResult` implements
`ResultInterface`.

**Migration:** change the parameter type. Code that relies on methods of
`TaskResult` not declared in `ResultInterface` (e.g. `removeElement()`) must
check the type first.

```php
// before
public function isDisabled(array $configuration, array $record = [], ?TaskResult $result = null): bool

// after
public function isDisabled(array $configuration, array $record = [], ?ResultInterface $result = null): bool
```

### Data targets: `DisableableInterface`

Issue: [#22](https://github.com/CPS-IT/import-export-core/issues/22)

**Affects:** data targets that support being disabled per record.

**Change:** the processor checks whether a data target is disabled only if
the target implements `Component\DisableableInterface`. Before, the extension's
processor checked for the extension's `AbstractComponent`.

**Migration:** implement `DisableableInterface` in data targets (or their base
class) that support `disabled`. Targets that do not implement it are never
skipped.

### Processor moved into the core

Issue: [#22](https://github.com/CPS-IT/import-export-core/issues/22)

**Affects:** code that uses the extension's `DataTransferProcessor`,
`TransferTask`, `TransferSet`, `DataStream`, `DataStreamInterface`,
`DemandInterface` or `TaskDemand`.

**Change:** these classes are part of the core
(`CPSIT\ImportExportCore\Service\` and `CPSIT\ImportExportCore\Domain\Model\`).
The processor has a different API:

* `process()` takes one `TransferTaskInterface` and returns a
  `ResultInterface`. `DemandProcessor::process()` processes all tasks of a
  demand with a shared result.
* A task that is not queued is read from its data source instead of being
  skipped.
* Queued records are removed from the queue after the task was processed.
* A task without data source or data target raises an
  `InvalidConfigurationException`.
* Records from an iterator are converted to an array; their keys are not
  kept. Sources that need keys must return arrays.
* A finisher cannot replace the result object.

**Migration:**

```php
// before (extension)
$processor->buildQueue($demand);
$records = $processor->process($demand); // array

// after (core)
$processor = new DataTransferProcessor();
$processor->buildQueue($demand);
$result = (new DemandProcessor($processor))->process($demand);
$records = $result->toArray();
```

Data sources that return objects which must be processed as arrays (e.g.
domain objects) have to convert them in the source, not in the processor.

### Factories moved into the core

Issue: [#23](https://github.com/CPS-IT/import-export-core/issues/23)

**Affects:** code that uses the extension's `FactoryFactory`,
`ComponentFactoryMap`, the component factories (`PreProcessorFactory` etc.),
`DataSourceFactory`, `DataTargetFactory`, `TransferTaskFactory` or
`TransferSetFactory`; configurations that rely on their behaviour.

**Change:** the core contains `ComponentRegistry`, one `ComponentFactory` for
all component roles, and `TransferTaskFactory`/`TransferSetFactory` in
`CPSIT\ImportExportCore\Factory\`. Differences:

* Component classes can be given as registered short name or as fully
  qualified class name. A missing `class` uses the default registered for the
  role; without default, an `InvalidConfigurationException` is raised.
* Configurable components always receive a configuration; a missing `config`
  is passed as `[]`. Components that do not accept an empty configuration
  raise an exception when they are created, not when they are used.
* A set that refers to an undefined task raises an
  `InvalidConfigurationException`. Before, the task was skipped.
* `TransferTaskFactory::create($identifier, $settings)` and
  `TransferSetFactory::create($identifier, $settings, $taskDefinitions)`
  replace `get($settings, $identifier)`. The set factory does not read the
  configuration handler; the caller passes the task definitions.
* Objects are created by an `InstantiatorInterface`. `ContainerInstantiator`
  clones the object returned by a PSR-11 container, like the extension cloned
  the result of `GeneralUtility::makeInstance()`.

**Migration:**

```php
// before (extension)
$set = $transferSetFactory->get($setSettings, 'legacyData');

// after (core)
$registry = new ComponentRegistry();
$registry->setDefault(DataSourceInterface::class, DataSourceDB::class);
$registry->setDefault(DataTargetInterface::class, DataTargetRepository::class);
$componentFactory = new ComponentFactory($registry, new ContainerInstantiator($container));
$setFactory = new TransferSetFactory(new TransferTaskFactory($componentFactory));

$configuration = $configurationHandler->getFullConfiguration();
$set = $setFactory->create('legacyData', $setSettings, $configuration['import']['tasks']);
```

Remove `set` entries for tasks that do not exist. Check components that are
configured without `config`: `isConfigurationValid([])` must be `true` for
them, or the configuration must be added.

### Pipeline contracts replace the component interfaces

Issue: [#26](https://github.com/CPS-IT/import-export-core/issues/26)

**Affects:** implementations of the component interfaces in
`CPSIT\ImportExportCore\Component\` (deprecated), code that reads the
components of a `TransferTask`, initializers that add records, finishers that
read records, post-processors that change the record before conversion.

**Change:** new interfaces in `CPSIT\ImportExportCore\Pipeline\`. Components
return values instead of changing arguments by reference. They receive their
configuration once, when they are created (`setConfiguration()`), not with
each call. The interfaces do not contain `isDisabled()`; the processor
evaluates the option `disable` of the configuration
([#24](https://github.com/CPS-IT/import-export-core/issues/24)).

| Deprecated (`Component\`) | Pipeline (`Pipeline\`) |
|---|---|
| `process(array $configuration, array &$records): bool` | `InitializerInterface::initialize(TaskContext $context): void` |
| `process(array $configuration, array &$record): bool` | `PreProcessorInterface::process(array $record): array` |
| `convert(array &$record, array $configuration): mixed` | `ConverterInterface::convert(array $record): mixed` |
| `process(array $configuration, mixed &$convertedRecord, array &$record): bool` | `PostProcessorInterface::process(mixed $convertedRecord, array $record): mixed` |
| `process(array $configuration, array &$records, array\|object &$result): bool` | `FinisherInterface::finish(TaskContext $context): void` |

Initializers and finishers receive a `Pipeline\TaskContext` with the task
key, the task, the result, the ID map, the checkpoint store and the
checkpoint the run started from
([#41](https://github.com/CPS-IT/import-export-core/issues/41)). The result
is `$context->result`. An initializer that resets the target should check
`$context->isResumed()` first.

Components implementing the deprecated interfaces keep working: the
component factory and `TransferTask` wrap them in adapters. The adapters
pass the configuration with each call and delegate `isDisabled()`, as before.
Differences:

* Initializers receive an empty list of records; records they add are not
  processed. They do not receive the `TaskContext`, so they cannot tell
  whether a run resumes an interrupted one. Initializers that reset the
  target (e.g. truncate or delete from tables) would remove the records the
  interrupted run already wrote. Before using a checkpoint store, migrate
  them to `Pipeline\InitializerInterface` and skip the reset if
  `$context->isResumed()`.
* Finishers receive an empty list of records and the result of the
  `TaskContext`.
* Changes of post-processors to `$record` are discarded; changes to
  `$convertedRecord` are kept.
* `TransferTask::get*()` return the adapters. Use
  `LegacyAdapterInterface::getComponent()` to get the wrapped component.

**Migration:** implement the pipeline interface, read the configuration from
the component (e.g. `ConfigurableTrait`) and return the result:

```php
// before
final class SetTitle implements \CPSIT\ImportExportCore\Component\PreProcessor\PreProcessorInterface
{
    public function process(array $configuration, array &$record): bool
    {
        $record['title'] = $configuration['value'];
        return true;
    }
    // isDisabled(), isConfigurationValid(), setConfiguration(), getConfiguration()
}

// after
final class SetTitle implements \CPSIT\ImportExportCore\Pipeline\PreProcessorInterface, ConfigurableInterface
{
    use ConfigurableTrait;

    public function process(array $record): array
    {
        $record['title'] = $this->configuration['value'];
        return $record;
    }

    public function isConfigurationValid(array $configuration): bool
    {
        return isset($configuration['value']);
    }
}
```

An initializer that resets the target skips the reset when the run resumes:

```php
final class TruncateTables implements \CPSIT\ImportExportCore\Pipeline\InitializerInterface, ConfigurableInterface
{
    use ConfigurableTrait;

    public function initialize(TaskContext $context): void
    {
        if ($context->isResumed()) {
            return;
        }
        // truncate the configured tables
    }
}
```

Components using the pipeline interfaces are disabled with the option
`disable` in their configuration (`true`, `expression` or
`if.result.hasMessage`), evaluated by the processor's
`ConditionEvaluatorInterface`. A component that has to decide itself, e.g.
with the deprecated option `disabled`, implements
`Component\DisableableInterface`.

### Queue moved into the core

Issue: [#40](https://github.com/CPS-IT/import-export-core/issues/40)

**Affects:** configurations using the extension's `DataSourceQueue` or
`DataTargetQueue`, code using `QueueItem` or `QueueItemRepository`, existing
items in the extension's queue table.

**Change:** `QueueItem`, `QueueRepositoryInterface` and an in-memory
repository are part of the core (`CPSIT\ImportExportCore\Queue\`), as are
`DataSourceQueue` and `DataTargetQueue`
(`CPSIT\ImportExportCore\Persistence\`). The extension provides the
repository for its database table. Differences:

* `DataSourceQueue` claims the items it reads (status processing). After the
  task, they are marked finished. Before, the status was never changed. If a
  task fails, its items stay in processing; `QueueRepositoryInterface::release()`
  sets them back to new.
* The payload is an array. Repositories store it as JSON. The checksum is
  `QueueItem::checksum($queue, $data)`.
* `DataSourceQueue`: the option `batchSize` is called `limit` (number of
  items per run). It is independent of the batch size of the processor.
* Queue identifiers are free strings; the prefix `import.` or `export.` is no
  longer required.
* `DataTargetQueue::persist()` raises an `UnexpectedValueException` for
  records that are not arrays.

**Migration:**

```yaml
# before
source:
  class: CPSIT\T3importExport\Persistence\DataSourceQueue
  config:
    identifier: import.news
    batchSize: 50

# after
source:
  class: CPSIT\ImportExportCore\Persistence\DataSourceQueue
  config:
    identifier: import.news
    limit: 50
```

Existing items in the queue table whose `data` is not a JSON object, or
whose checksum was computed the old way, have to be converted or enqueued
again.

### `DataStreamInterface` holds a stream

Issue: [#40](https://github.com/CPS-IT/import-export-core/issues/40)

**Affects:** implementations of `DataStreamInterface`, callers of
`setStreamBuffer()` and `getStreamBuffer()`.

**Change:** the output of an export is held in a PSR-7 `StreamInterface`
instead of a string. `DataStreamInterface` declares `getStream()` and
`setStream()`. `getStream()` never returns null; `DataStream` starts with an
empty `Stream\TemporaryStream`, which keeps up to 2 MB in memory and moves
larger content to a temporary file. `setStreamBuffer()` and
`getStreamBuffer()` are deprecated and work on the stream: they replace it
and read its whole content. `getStreamBuffer()` returns null for an empty
stream, also after `setStreamBuffer('')`.

**Migration:** implementations of `DataStreamInterface` must add
`getStream()` and `setStream()`; extending `DataStream` covers both. Callers
should write to and read from the stream instead of passing one string:

```php
// before
$dataStream->setStreamBuffer($xml);
file_put_contents($path, $dataStream->getStreamBuffer());

// after
$stream = $dataStream->getStream();
foreach ($chunks as $chunk) {
    $stream->write($chunk);
}

$stream->rewind();
$file = fopen($path, 'wb');
while (!$stream->eof()) {
    fwrite($file, $stream->read(8192));
}
fclose($file);
```

### `UnchangedRecordFilter` compares the pre-processed record

Issue: [#62](https://github.com/CPS-IT/import-export-core/issues/62)

**Affects:** tasks with `UnchangedRecordFilter` and ID map settings,
subclasses of `DataTransferProcessor` that override or call
`recordMapping()`, code that compares ID map checksums with
`IdMapping::checksum()`.

**Change:** filters implementing the new `ProcessedRecordFilterInterface` run
after the pre-processors; `UnchangedRecordFilter` is one of them. The
processor stores the checksum of the pre-processed record without its ID
field (`IdMapping::recordChecksum($record, $sourceIdField)`) instead of
`IdMapping::checksum($sourceRecord)`. `recordMapping()` receives the
pre-processed record as second parameter.

**Migration:** nothing to configure. Checksums stored before the upgrade do
not match, so the first run writes all records once and stores the new
checksums. Subclasses pass the pre-processed record:

```php
// before
$this->recordMapping($sourceRecord, $persistedRecord, $target, $settings, $key);

// after
$this->recordMapping($sourceRecord, $processedRecord, $persistedRecord, $target, $settings, $key);
```

Code that compares checksums uses `IdMapping::recordChecksum()` with the
pre-processed record and the source ID field.

### `RenderContentInterface` removed

Issue: [#70](https://github.com/CPS-IT/import-export-core/issues/70)

**Affects:** classes implementing `CPSIT\ImportExportCore\RenderContentInterface`.

**Change:** the interface is removed. The core does not render content;
t3import_export removes TypoScript content rendering in its next major version
(dwenzel/t3import_export#75).

**Migration:** remove the interface from the class, or declare an own interface
in the package that renders content.
