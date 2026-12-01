# DataSourceQueue

`CPSIT\ImportExportCore\Persistence\DataSourceQueue`

Role: data source (key `source` in the task)

Reads records from a queue. Together with
[DataTargetQueue](../../Components.md#datatargetqueue) it splits a transfer
into stages: a first task writes records into the queue, a second task
reads them in portions of `limit` records and processes them, e.g. one
portion per scheduler run.

When the records are read, the source claims up to `limit` new items of the
queue, in the order they were added, and marks them as processing. The
records are the data of the items, as they were written into the queue.

After the task:

* If the task completed, all claimed items are marked as finished: after
  `persistAll()` of the target, before the finishers. This includes items
  whose records were skipped by a filter.
* If the task failed, all claimed items not finished yet are marked as
  failed. This includes items not read yet and items of batches the target
  already committed. Failed items are processed again only if they are
  enqueued again with `requeue` (`DataTargetQueue` with `allowUpdate`).
* If the repository implements `ClaimAwareQueueRepositoryInterface`, e.g.
  `DbalQueueRepository`, only items still in processing with the claim of
  this run are marked as finished or failed. Items released and claimed
  again, finished or failed in the meantime are left as they are, and items
  that no longer exist are skipped. An item released or enqueued again
  while the run processes it stays new and is processed again by a later
  run.

Items of an interrupted run stay in processing until the application
releases them (`QueueRepositoryInterface::release()`).

The source is not resumable; claimed items are not claimed again by the
next run. Note that the processor still resumes a failed task from its
checkpoint if the target is batch aware and the processor has a checkpoint
store: the next run claims new items and skips as many records as the failed
run had processed. These items are then marked as finished without being
written. Clear the checkpoint of the task after a failed run, or run such
tasks without a checkpoint store.

## When to use

* An import with an expensive step, e.g. creating files or sending
  requests, that should process a limited number of records per run.
* Decoupling reading from writing: the first task reads a large source
  quickly, later runs process the queue in portions.

## Requirements

* The constructor needs a `QueueRepositoryInterface`: `InMemoryQueueRepository`
  (only for one process, e.g. tests), `DbalQueueRepository` of the core, or a
  repository of the application. The default instantiator
  (`new $className()`) cannot create the source; use a
  `ContainerInstantiator` with a container that provides it. See
  [Writing components](../../../Developer/Components.md#dependencies) and
  [Persistence](../../../Developer/Persistence.md).
* `DbalQueueRepository` needs its table, see
  [Persistence](../../../Developer/Persistence.md#tables-of-the-core).

## Options

| Name | Type | Default | Required | Description |
|---|---|---|---|---|
| `identifier` | string | | yes | Name of the queue. Must not be empty. Use the same name as in `DataTargetQueue`. |
| `limit` | int | 10 | no | Maximum number of items per run. Must be at least 1. |

An invalid configuration throws an `InvalidConfigurationException` (code
1451659793) when the task is created.

## Simple example

Processes up to 10 records of the queue `news` per run:

```yaml
source:
  class: CPSIT\ImportExportCore\Persistence\DataSourceQueue
  config:
    identifier: news
```

## Complex example

The set `news` has two tasks. `collect` reads all news from the legacy
database and writes them into the queue `news`; a record that is already in
the queue with the same content is set back to new. `process` reads up to
200 records per run from the queue and writes them into the target table:

```yaml
import:
  tasks:
    collect:
      label: Collect news
      source:
        class: CPSIT\ImportExportCore\Dbal\DataSourceDBAL
        config:
          connection: legacy
          table: tx_news
          cursorField: uid
      target:
        class: CPSIT\ImportExportCore\Persistence\DataTargetQueue
        config:
          identifier: news
          allowUpdate: true
    process:
      label: Process news
      source:
        class: CPSIT\ImportExportCore\Persistence\DataSourceQueue
        config:
          identifier: news
          limit: 200
      preProcessors:
        10:
          class: CPSIT\ImportExportCore\Processor\SetValuesPreProcessor
          config:
            values:
              pid: 12
      target:
        class: CPSIT\ImportExportCore\Dbal\DataTargetDBAL
        config:
          table: tx_news
          key: [uid]
          idField: uid
  sets:
    news:
      tasks: collect, process
```

Run the set once to fill the queue and process the first 200 records; then
run the task `process` until the queue has no new items.

See the options in the generated
[reference](../../Components.md#datasourcequeue).
