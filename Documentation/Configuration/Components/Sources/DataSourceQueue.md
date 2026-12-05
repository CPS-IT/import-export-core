# DataSourceQueue

`CPSIT\ImportExportCore\Persistence\DataSourceQueue`

Identifier: `source.queue@1`

Role: data source (key `source` in the task)

Reads records from a queue. Together with
[DataTargetQueue](../Targets/DataTargetQueue.md) it splits a transfer
into stages: a first task writes records into the queue, a second task
reads them in portions of `limit` records and processes them, e.g. one
portion per scheduler run.

When the records are read, the source claims up to `limit` new items of the
queue, in the order they were added, and marks them as processing. The
records are the data of the items, as they were written into the queue.
They are returned one by one: the processor reads only as many records as it
needs for the current batch (`batchSize`), so with a `limit` above the batch
size, the items of later batches are not read yet while a batch is
processed.

During and after the task:

* If the target writes each batch on its own (it implements
  `BatchAwareInterface`, e.g. `target.database@1`), the items of a batch are
  marked as finished after the batch was written. If the task has `idMap`
  and recording the mappings of a written batch fails, that batch is marked
  as failed; enqueued again, its records are written again. This does not
  apply to records read in advance for a set.
* If the task completed, all remaining claimed items are marked as
  finished: after `persistAll()` of the target, before the finishers. This
  includes items whose records were skipped by a filter.
* If the task failed, the items that were read and are not finished are
  marked as failed: the batch that failed, or all items read in the run if
  the target does not write batches on its own. Failed items are processed
  again only if they are enqueued again with `requeue` (`DataTargetQueue`
  with `allowUpdate`).
* If the task failed, the items that were claimed but not read yet are
  released: they are set back to new, without claim, and the next run
  claims them again. This needs a repository implementing
  `ClaimReleasingQueueRepositoryInterface`, e.g. `DbalQueueRepository` or
  `InMemoryQueueRepository`; with other repositories, they are marked as
  failed too. The items not read are released before the others are marked
  as failed.
* If the repository implements `ClaimAwareQueueRepositoryInterface`, e.g.
  `DbalQueueRepository`, only items still in processing with the claim of
  this run are marked as finished, failed or released. Items released and claimed
  again, finished or failed in the meantime are left as they are, and items
  that no longer exist are skipped. An item released or enqueued again
  while the run processes it stays new and is processed again by a later
  run.

Items of an interrupted run stay in processing until the application
releases them (`QueueRepositoryInterface::release()`).

The source is not resumable (`NonResumableSourceInterface`); claimed items
are not claimed again by the next run. The processor neither saves nor uses a
checkpoint for a task with this source, since each run claims new items.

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

<!-- generated:options source.queue@1 -->

- `identifier` (string, required, not empty): Name of the queue, e.g. the same as in `target.queue@1`.
- `limit` (integer, default `10`, minimum 1): Maximum number of items per run.

<!-- /generated:options -->

An invalid configuration throws an `InvalidConfigurationException` (code
1451659793) when the task is created.

## Simple example

Processes up to 10 records of the queue `news` per run:

```yaml
source:
  component: source.queue@1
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
        component: source.database@1
        config:
          connection: legacy
          table: tx_news
          cursorField: uid
      target:
        component: target.queue@1
        config:
          identifier: news
          allowUpdate: true
    process:
      label: Process news
      source:
        component: source.queue@1
        config:
          identifier: news
          limit: 200
      preProcessors:
        10:
          component: processor.set-values@1
          config:
            values:
              pid: 12
      target:
        component: target.database@1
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

See also the generated
[reference](../../Components.md#datasourcequeue).
