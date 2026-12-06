# Sources, targets and queue

## Data sources

`Persistence\DataSourceInterface::getRecords(array $configuration): iterable`
returns the records of a task. The processor passes the configuration of the
source if it implements `ConfigurableInterface`, otherwise an empty array.

Return a generator to read records lazily; the processor then holds only one
batch in memory (with `collectRecords: false`). Records read in advance with
`buildQueue()` are held in memory and lose their keys.

Optional interfaces:

| Interface | Purpose |
|---|---|
| `ResumableSourceInterface` | `getCursor()` returns the position after the last record yielded, `resumeFrom($cursor)` makes the next `getRecords()` start there. The processor stores the cursor in the checkpoint after each batch, see [State](State.md#checkpoints). |
| `NonResumableSourceInterface` | marker interface: the processor neither saves nor uses a checkpoint for the task, also if the source implements `ResumableSourceInterface`. For sources that return other records in each run, e.g. that claim records like `DataSourceQueue`, see [State](State.md#checkpoints). |
| `CompletableSourceInterface` | `complete($result)` is called after `persistAll()` of the target, before the finishers, e.g. to mark read items as done. It is not called if processing fails. |
| `BatchCompletableSourceInterface` | `completeBatch($recordCount, $result)` is called after each batch that a batch aware target wrote (after `flushBatch()`, the ID mappings of the batch and `BatchProcessed`, before the checkpoint), with the number of records of the batch: the next `$recordCount` records the source returned in this run that were not part of an earlier batch, including skipped records. Not called for targets that are not batch aware, for records passed with `withQueue()` or read in advance with `buildQueue()`, and in runs that skip records for a checkpoint. |
| `PartialBatchCompletableSourceInterface` | extends `BatchCompletableSourceInterface`: if the target rejected records of the batch (`ReportsRejectedRecordsInterface`), `completeBatchExcept($recordCount, $rejectedPositions, $result)` is called instead of `completeBatch()`, with the positions of the rejected records in the batch (from 0, ascending). Records skipped by a filter, a disabled target or because `persist()` returned `false` are not part of the positions. `DataSourceQueue` marks the items at these positions as failed. |
| `FailureAwareInterface` | `fail($error)` is called if the task fails, see [Failed tasks](#failed-tasks). |

## Data targets

`Persistence\DataTargetInterface`:

* `persist(array|object $object, ?array $configuration = null)` is called for
  each record. The configuration is that of the target, or null if it is not
  configurable. Return `false` if the record was not written, e.g. because it
  is already in the target: the processor counts it as skipped instead of
  persisted, does not collect it in the result and records no ID mapping for
  it. Any other return value, including `true`, `null` and no return value,
  means that the record was written (or will be, on `flushBatch()` or
  `persistAll()`). A target that finds out only later that it did not write
  a record reports it with `ReportsRejectedRecordsInterface`.
* `persistAll(mixed $result = null, ?array $configuration = null)` is called
  once after the last batch, if records were read.

Optional interfaces:

| Interface | Purpose |
|---|---|
| `BatchAwareInterface` | `flushBatch($result)` is called after each batch, e.g. to write buffered records and commit a transaction. Checkpoints are saved only for batch aware targets, because only they are known to have written the batch. |
| `IdentifyingTargetInterface` | `getTargetId($record, $position)` returns the ID of a written record. Required for tasks with `idMap`, see [State](State.md#id-map). The processor asks after `flushBatch()` for batch aware targets, after `persist()` for others, and not for records for which `persist()` returned `false` or that the target rejected (`ReportsRejectedRecordsInterface`). The target identifies the record by `$position`, see [Positions of written records](#positions-of-written-records). |
| `ReportsRejectedRecordsInterface` | `isRejected($record, $position)` tells whether the target did not write a record it accepted in `persist()` (the record as passed to `persist()`), e.g. a file that the server rejected when the batch was written. The processor asks after `flushBatch()` for batch aware targets, right after `persist()` for others. A rejected record is counted as skipped, is not collected in the result and gets no ID mapping. With a source that returns all records in each run, an `idMap` and `filter.unchanged`, it is written again in the next run. `DataSourceQueue` marks its item as failed (with batch aware targets), so it can be enqueued again with `$requeue = true`; a source with its own change tracking decides itself. The target identifies the record by `$position`, see [Positions of written records](#positions-of-written-records). |
| `Component\DisableableInterface` | `isDisabled($configuration, $record, $result)`: the target skips the record. |
| `EmptyRunAwareInterface` | `persistEmptyRun($result, $configuration)` is called instead of `persistAll()` if the source returned no records, e.g. to replace the output of the previous run. Not called when a run resumed from a checkpoint. `DataTargetCSV` implements it. |
| `FailureAwareInterface` | `fail($error)` is called if the task fails, see [Failed tasks](#failed-tasks). |

## Positions of written records

`IdentifyingTargetInterface::getTargetId()` and
`ReportsRejectedRecordsInterface::isRejected()` receive the record as passed
to `persist()` and its position: the 0-based index of the `persist()` call
that received the record. Every call of `persist()` counts, also one that
returned `false`; records skipped before `persist()`, e.g. by a filter or a
disabled target, do not.

* Batch aware targets: positions count from the last `flushBatch()`. The
  first record of each batch passed to `persist()` has position 0.
* Other targets: positions count from the start of the transfer (the task)
  and continue across batches. A target used for several tasks starts again
  at 0 after `persistAll()` and, implementing `FailureAwareInterface`, in
  `fail()`: after a failed task, `persistAll()` is not called.

The processor starts at 0 for each task, also after a failed task. A task
run from a listener of another task, e.g. of `BatchProcessed`, must not use
the target instance of the outer task: its `persistAll()` would reset the
count of the target, while the processor continues the outer task. Equal
records, e.g. two new records after `processor.target-id@1` removed the ID
field, have different positions: identify records by position, not by
value.

A batch aware target, for example:

```php
public function persist(array|object $object, ?array $configuration = null): bool
{
    if ($this->flushed) {
        // The processor asked for the IDs of the last batch after flushBatch().
        $this->ids = [];
        $this->position = 0;
        $this->flushed = false;
    }
    $position = $this->position++; // also for records that are not written
    // ... write the record, return false if it is not written ...
    $this->ids[$position] = $id;

    return true;
}

public function flushBatch(ResultInterface $result): void
{
    // ... commit ...
    $this->flushed = true;
}

public function getTargetId(array|object $record, int $position): string
{
    return $this->ids[$position]
        ?? throw new \LogicException('No record was written at this position.', 1700000001);
}
```

## Failed tasks

Sources and targets implementing `Persistence\FailureAwareInterface` are told
when a task fails:

```php
public function fail(\Throwable $error): void;
```

If an exception ends a task (while preparing it, e.g. reading the checkpoint
or opening the source, in an initializer, while reading or writing records,
or in `persistAll()`), the processor calls `fail()` with this exception,
first on the target, then on the source, and passes the exception on. If
`complete()` of the source throws, only the source is told, see below. The
checks of `process()` before that (no target, ID map settings without
`IdentifyingTargetInterface`) tell neither. This is the same order as `persistAll()` before
`complete()`: the target rolls back its transaction before the source updates
its own state, which may use the same connection. Use it to undo or mark what
the run left open, e.g. to roll back a transaction. Initializers and
finishers are not told.

`fail()` is only called on a component that did not commit yet. The target
committed once `persistAll()` (or `persistEmptyRun()`, or neither if no
records were read) returned, the source once `complete()` returned (or, for
sources that do not implement `CompletableSourceInterface`, at the same
point). If `complete()` throws, only the source gets `fail()`. If a finisher
throws, neither gets `fail()`: `fail()` is never called after `persistAll()`
or `complete()` of the same component returned.

If a finisher throws, the checkpoint of the task is cleared, since all
records were written: the next run starts from the beginning, as after a
completed run, and writes the records again. Targets that only insert
(e.g. `DataTargetDBAL` without `key`) write them a second time. If clearing
the checkpoint throws, the exception is added to the result as an error
message (`DataTransferProcessor::ERROR_CHECKPOINT_CLEAR_THREW`), and the
exception of the finisher is passed on.

In all cases, `TaskFailed` is dispatched after `fail()` and the checkpoint
were handled, before the exception is passed on, see
[Events](Processing.md#events).

If `fail()` throws, the exception is added to the result as an error message
(`DataTransferProcessor::ERROR_FAIL_THREW`), the other component is still
told, and the exception that ended the task is passed on. The exception of
`fail()` is reported in the result only: callers that do not inspect the
result do not see it.

| Class | `fail()` |
|---|---|
| `Dbal\DataTargetDBAL` | rolls back the transaction of the current batch; earlier batches stay committed |
| `Persistence\DataSourceQueue` | marks the items read and not finished as failed: the batch that failed, or all items read in the run if the target is not batch aware. Items of batches a batch aware target wrote are already finished. Items claimed but not read yet are released (back to new, without claim token) if the repository implements `ClaimReleasingQueueRepositoryInterface`, otherwise marked as failed too. With a `ClaimAwareQueueRepositoryInterface`, only items still claimed by the run are changed. Enqueue failed items again with `$requeue = true` to process them again |

## Files

The sources and targets in `File\` read and write CSV and XML files:

| Class | Purpose |
|---|---|
| `File\DataSourceCSV` | reads one record per row; resumable |
| `File\DataSourceXML` | reads one record per element, with `XMLReader` (`element`) or XPath (`expression`); resumable |
| `File\DataTargetCSV` | writes one row per record |
| `Persistence\NullDataSource`, `Persistence\NullDataTarget` | no records, nothing written |

Options: [Configuration/Components.md](../Configuration/Components.md).

### Resource loaders

Sources do not open files themselves. They pass the value of `file` or `url`
to a `Resource\ResourceLoaderInterface`, which returns a PSR-7 stream:

| Loader | Locations |
|---|---|
| `FileResourceLoader` (default) | paths, resolved by a `PathResolverInterface` |
| `HttpResourceLoader` | `http` and `https` URLs, with a PSR-18 client and a PSR-17 request factory (packages psr/http-client and psr/http-factory) |
| `DelegatingResourceLoader` | the first of its loaders that supports the location |

`Resource\PathResolver` resolves paths relative to a base directory, by
default the working directory. It rejects absolute paths, stream wrappers
(`scheme://`), `..` segments, symbolic links that lead out of the base
directory, and executable file names (see below), so a configuration cannot
read or write other files of the system. `DataTargetCSV` uses a path resolver
as well.

Loading URLs is not enabled by default. A configuration with `url` could
make the application request any address its HTTP client reaches, so an
application adds `HttpResourceLoader` only if it needs it, with the hosts it
expects:

```php
new HttpResourceLoader($httpClient, $requestFactory, ['data.example.org', '*.example.com']);
```

An entry is matched against the host and the port of the URL:

* `data.example.org`: this host with the default port of the scheme (80 for
  `http`, 443 for `https`, also when the URL names it explicitly)
* `data.example.org:8443`: this host with port 8443 only
* `*.example.com`, `*.example.com:8443`: the subdomains of example.com, with
  the default port or the given port
* `[2001:db8::1]`, `[2001:db8::1]:8443`: an IPv6 address in brackets

Malformed entries (e.g. `example.org:`, `example.org:abc`, an IPv6 address
without brackets or a URL instead of a host) are not rejected and never
match; `*` has no special meaning and does not allow all hosts.

A URL with another host or port throws a `MissingResourceException`
(`HttpResourceLoader::ERROR_HOST_NOT_ALLOWED`) before a request is sent.
Without the list, all hosts and ports are allowed.

The loader follows redirects itself (301, 302, 303, 307, 308), at most
`HttpResourceLoader::MAX_REDIRECTS` (5), with a GET request. The target of
each redirect must be an `http` or `https` URL with an allowed host and port
as well; otherwise the same exceptions are thrown. A redirect
from `https` to `http` is not followed (`ERROR_REQUEST_FAILED`). Default
headers configured on the client are sent with every request, also to the
target of a redirect.

The PSR-18 client must not follow redirects itself, as the loader cannot
check them then. `sendRequest()` of Guzzle does not follow redirects; the
`Psr18Client` of Symfony does by default, configure it with
`max_redirects: 0`.

### File types

Each file component accepts only its own file types in `file`:

| Component | Default (`DEFAULT_FILE_EXTENSIONS`) |
|---|---|
| `DataSourceCSV`, `DataTargetCSV` | `csv`, `tsv`, `txt` |
| `DataSourceXML`, `ValidateXMLFinisher` | `xml` |
| `schema` of `ValidateXMLPreProcessor` and `ValidateXMLFinisher` | `xsd` |

Another type throws an `InvalidConfigurationException`
(`FileTypePolicy::ERROR_NOT_ALLOWED`) before the file is opened or created.
The application sets other types as constructor argument; a task
configuration cannot change them:

```php
new DataSourceCSV($loader, new FileTypePolicy(['csv', 'dat']));
```

Executable files are never allowed, by `FileTypePolicy` and by
`PathResolver`: names ending in `.php`, `.php3` to `.php8`, `.phpsh`,
`.phtml`, `.pht`, `.phar`, `.shtml`, `.cgi` or `.pl`, also with a further
extension (`a.php.csv`), and `.htaccess`. The pattern is the default
`fileDenyPattern` of TYPO3. URLs (`url`) are not checked, since their path
often has no file extension.

The loader and the path resolver are constructor arguments. Without them,
`FileResourceLoader` and `PathResolver` with the working directory are used.
Applications pass their own, e.g. through the container and a
`ContainerInstantiator` (see [Components](Components.md#dependencies)):

```php
use CPSIT\ImportExportCore\File\DataSourceCSV;
use CPSIT\ImportExportCore\Resource\DelegatingResourceLoader;
use CPSIT\ImportExportCore\Resource\FileResourceLoader;
use CPSIT\ImportExportCore\Resource\HttpResourceLoader;
use CPSIT\ImportExportCore\Resource\PathResolver;

$loader = new DelegatingResourceLoader(
    new FileResourceLoader(new PathResolver('/var/import')),
    new HttpResourceLoader($httpClient, $requestFactory),
);
$source = new DataSourceCSV($loader);
```

The extension t3import_export resolves `EXT:` paths with its own path
resolver.

### Large files and resuming

Both sources return generators and read the file while the processor
processes the records, so only one batch is held in memory (`DataSourceXML`
with `expression` loads the whole document). Both implement
`ResumableSourceInterface`: `DataSourceCSV` continues at the stored position
in the file, `DataSourceXML` reads the file again and skips the records up
to the stored record number.

Records of files have no ID of their own. Use a field of the file as source
ID for the ID map, or `recordNumberField`, which adds the number of the
record. The record number only identifies a record as long as records are
not inserted or removed in the file.

## Queue

A queue stages records between two tasks: one task writes records into a
queue (`DataTargetQueue`), another one reads them in portions
(`DataSourceQueue`), e.g. once per scheduler run.

`Queue\QueueRepositoryInterface` stores the items:

| Method | Description |
|---|---|
| `enqueue($queue, $data, $requeue = false)` | adds a record unless an item with the same checksum exists; with `$requeue`, an existing item is set back to new |
| `claim($queue, $limit)` | returns up to `$limit` new items in the order they were added and marks them as processing |
| `complete($item)`, `fail($item)` | mark an item as finished or failed |
| `release($queue)` | sets items in processing back to new, e.g. after an interrupted run |
| `count($queue, $status)` | number of items with a `QueueItemStatus` |

Implementations: `InMemoryQueueRepository` (tests, single runs) and
`Dbal\Queue\DbalQueueRepository` (table `import_export_queue_item`). The
payload is an array, stored as JSON; the checksum is
`QueueItem::checksum($queue, $data)`.

Both implement `Queue\ClaimAwareQueueRepositoryInterface`: each claim gets a
token (`QueueItem::$claimToken`), and `completeClaimed($item)` and
`failClaimed($item)` mark an item as finished or failed only while it is still
in processing with that token. They return whether the item was changed.

Both also implement `Queue\ClaimReleasingQueueRepositoryInterface`, which
extends it: `releaseClaimed($item)` sets an item back to new and removes its
claim token, again only while it is in processing with the token of `$item`.
Unlike `release($queue)`, it does not touch items claimed by other runs.
Applications that register their own queue repository in a container built
with `CoreServices` should alias `ClaimReleasingQueueRepositoryInterface`
(and `ClaimAwareQueueRepositoryInterface`) to it as well; otherwise these
interfaces resolve to the placeholder `UnconfiguredQueueRepository`, which
throws when used.

`DataSourceQueue` claims up to `limit` items when the processor requests the
first record and returns their records one by one. An item counts as read
when its record was returned; the processor reads only as many records as
it needs for the current batch, so items of later batches are not read yet
(records read in advance with `buildQueue()` are all read).

* After each batch that a batch aware target wrote, the processor calls
  `completeBatch()`, and the items of that batch are marked as finished. If
  recording the ID mappings after `flushBatch()` fails, `completeBatch()` is
  not called and the written batch is marked as failed; this is
  conservative: enqueued again with `$requeue = true`, its records are
  written again. The items of skipped records of the batch are marked as
  finished too: records a filter did not accept, that a disabled target
  skipped, or for which `persist()` returned `false` (e.g. a duplicate).
  They are not processed again unless enqueued again with
  `$requeue = true`.
* The items of records that the target rejected after `flushBatch()`
  (`ReportsRejectedRecordsInterface`) are marked as failed instead: the
  processor calls `completeBatchExcept()` with their positions in the
  batch (`PartialBatchCompletableSourceInterface`). Like the items of a
  failed task, they are processed again once enqueued again with
  `$requeue = true`. Before 0.10, they were marked as finished.
* `complete()` marks all remaining claimed items as finished. If a finisher
  fails afterwards, the items stay finished. If `complete()` itself throws,
  only the source is told (`fail()`), and the items not finished yet are
  marked as failed although the target committed them; enqueuing them again
  writes them again.
* If a task fails, `fail()` marks the items read and not finished as
  failed: the batch that failed, or all items read in the run if the target
  is not batch aware (it may hold the records until `persistAll()`). Items
  claimed but not read yet are released with `releaseClaimed()` first, so
  that the next run claims them again. If the repository does not implement
  `ClaimReleasingQueueRepositoryInterface`, they are marked as failed too.
  If releasing or failing an item throws, the exception is passed on and
  the remaining items stay in processing until `release()` is called.
* In a queue-to-queue task, `DataTargetQueue` writes each record at once
  and is batch aware: if batch k fails, the items of the earlier batches
  stay finished and their records stay in the target queue. Records of
  batch k written before the failure stay there as well; when the failed
  items are enqueued again and processed, they are skipped as duplicates
  (or set back to new with `allowUpdate`). This does not apply to records
  read in advance with `buildQueue()`: they get no `completeBatch()`, so all
  items read are marked as failed.
* Only items claimed by `getRecords()` of `DataSourceQueue` are released.
  Items a subclass adds to the protected `$claimed` itself are treated as
  read and marked as failed, as in 0.7.

If the repository implements `ClaimAwareQueueRepositoryInterface`, all of
these change only items still claimed by the run: items released and claimed again
by another run, or finished or failed in the meantime, are not changed, and
items that no longer exist are skipped without an exception. An item released
or enqueued again with `$requeue = true` while the run processes it stays new
and is processed again by a later run. Items of a run
that ended without `fail()`, e.g. because the process was killed, stay in
processing until `release()` is called.

## Database (Doctrine DBAL)

The classes in `Dbal\` require the package `doctrine/dbal` (^4.3), which is
only suggested by the core.

* `ConnectionProviderInterface` provides connections by name.
  `ConnectionRegistry` holds connections created elsewhere, e.g. by
  `DriverManager`. Sources, targets and pre-processors name the connection in
  their configuration (`connection`, default `default`), so a task can read
  from one database and write to another.
* `DataSourceDBAL` reads a table, with conditions (`where`, `filter`), and
  can read in pages and resume with `cursorField`. It implements
  `ResumableSourceInterface`.
* `DataTargetDBAL` inserts or updates rows (`key`) and reports their IDs
  (`idField`). With `mode: update-only`, it only updates existing rows. It
  implements `BatchAwareInterface` (one transaction per batch),
  `IdentifyingTargetInterface`, `FailureAwareInterface` (rolls back the open
  transaction) and `DisableableInterface` (in mode `update-only`, records
  that would not be written are skipped before `persist()`).
* `RelationListPreProcessor` reads the related IDs of a record from a relation
  (MM) table.

Options: [Configuration/Components.md](../Configuration/Components.md).

```php
use CPSIT\ImportExportCore\Dbal\ConnectionRegistry;
use Doctrine\DBAL\DriverManager;

$connections = new ConnectionRegistry([
    'default' => DriverManager::getConnection($targetParams),
    'legacy' => DriverManager::getConnection($sourceParams),
]);
```

The components get the connection provider through their constructor, so
they are created with a `ContainerInstantiator`, see
[Components](Components.md#dependencies).

### Tables of the core

`DbalIdMap`, `DbalCheckpointStore` and `DbalQueueRepository` store their data
in own tables. They implement `Dbal\Schema\TableProviderInterface`, and
`Dbal\Schema\SchemaInstaller` creates the tables:

```php
use CPSIT\ImportExportCore\Dbal\Schema\SchemaInstaller;

$installer = new SchemaInstaller($connection);
$installer->getStatements($idMap, $checkpoints, $queue); // SQL, without executing it
$installer->install($idMap, $checkpoints, $queue);
```

Missing tables are created and missing columns are added. Nothing is changed
or dropped, so it can run repeatedly, e.g. in a setup command. Applications
with their own schema tools can use the table definitions of `getTables()`
instead.

| Class | Default table |
|---|---|
| `Dbal\State\DbalIdMap` | `import_export_id_map` |
| `Dbal\State\DbalCheckpointStore` | `import_export_checkpoint` |
| `Dbal\Queue\DbalQueueRepository` | `import_export_queue_item` |

The table name is the second constructor argument.

On MySQL and MariaDB, the columns `namespace` and `source_id` of the ID map
get a binary collation (`utf8mb4_0900_bin` on MySQL 8.0.17 or later,
`utf8mb4_nopad_bin` on MariaDB, `utf8mb4_bin` on MySQL 5.7), since source IDs
are external values that may differ only in case. The collation is chosen by
the platform of the connection; if the connection has a `serverVersion`, it
must match the server. Otherwise the default collation of the database
applies, which is usually case-insensitive. With `utf8mb4_bin`, trailing
spaces are still ignored. Tables created with other schema tools need the
same collation. The other key columns hold names from the configuration
(checkpoint `task_key`, queue name `queue`) or hexadecimal values (`checksum`,
`claim_token`) and keep the default collation.

## Export streams

`Domain\Model\DataStreamInterface` holds the output of an export in a PSR-7
`StreamInterface` (`getStream()`, `setStream()`). `DataStream` starts with a
`Stream\TemporaryStream`, which keeps up to 2 MB in memory and moves larger
content to a temporary file. Targets write to the stream in chunks instead of
building one string.
