# DataTargetQueue

`CPSIT\ImportExportCore\Persistence\DataTargetQueue`

Identifier: `target.queue@1`

Role: data target (key `target` in the task)

Writes records into a queue. Another task reads them with
[DataSourceQueue](../Sources/DataSourceQueue.md), e.g. in portions per
scheduler run. See [Queue](../../../Developer/Persistence.md#queue).

Each record becomes a queue item with the status new. The item is identified
by a checksum of the queue name and the record, encoded as JSON
(`QueueItem::checksum()`). The order of the fields is part of the checksum:
the same fields in another order, e.g. from another source or after a
change of the pre-processors, are another item, so the record is enqueued
again.
If an item with the same checksum is already in the queue, the record is
skipped. With `allowUpdate`, the existing item is set back to new instead,
whatever its status (new, processing, finished or failed), so it is
processed again.

The record is written to the queue repository at once; the target has no
transaction and does nothing after a batch or at the end of the task. It is
batch aware (`BatchAwareInterface`), so the processor treats each batch as
written once it is processed. This relies on the repository writing each
record in `enqueue()`, as `InMemoryQueueRepository` and
`DbalQueueRepository` do.

## Failed tasks

If a task with this target fails, the records written before the failure
stay in the queue; the target does not remove them.

* In a queue-to-queue task (source [DataSourceQueue](../Sources/DataSourceQueue.md)),
  the items of the source are finished after each batch. If batch k fails,
  the items of the earlier batches stay finished, the items of batch k are
  marked as failed and the items not read yet are released. Records of
  batch k written before the failure are already in the target queue: when
  the failed items are enqueued again (`$requeue = true`) and processed,
  these records are skipped as duplicates, or set back to new with
  `allowUpdate`. Records read in advance with `buildQueue()` get no
  `completeBatch()`: if such a task fails, all items read are marked as
  failed, including those of earlier batches.
* With a checkpoint store, a task with another source saves a checkpoint
  after each batch and continues after the last batch in its next run.
  Records of the failed batch written before the failure are skipped as
  duplicates then, or set back to new with `allowUpdate`. Tasks whose source
  implements `NonResumableSourceInterface`, such as `DataSourceQueue`, get no
  checkpoint.

## When to use

* An import is split into two steps: one task reads all records quickly from
  the source, another task processes them in small portions, e.g. because
  processing a record is slow.
* Records that failed in the second step should be enqueued again in the
  next run of the first step (`allowUpdate: true`).

## Requirements

* The constructor needs a `QueueRepositoryInterface`:
  `InMemoryQueueRepository` (tests, single runs) or
  `Dbal\Queue\DbalQueueRepository` (table `import_export_queue_item`). The
  default instantiator (`new $className()`) cannot create the target; use a
  `ContainerInstantiator` with a container that provides it. See
  [Writing components](../../../Developer/Components.md#dependencies).
* `DataSourceQueue` of the reading task must use the same repository.

## Options

<!-- generated:options target.queue@1 -->

- `identifier` (string, required, not empty): Name of the queue.
- `allowUpdate` (boolean, default `false`): Records already in the queue are set back to new instead of being skipped.

<!-- /generated:options -->

`identifier` is an option in `config`, not the key `identifier` next to
`class`. An invalid configuration throws an `InvalidConfigurationException`
(code 1451659793) when the task is created.

Errors while records are written:

| Exception | Code | When |
|---|---|---|
| `UnexpectedValueException` | 1794400111 | The record is not an array, e.g. a converter returned an object. |
| `JsonException` | | The record cannot be encoded as JSON, e.g. a string that is not valid UTF-8. Thrown by the queue repository (`QueueItem::encode()`), not wrapped in a `PersistenceException`. |

A skipped record is counted as skipped in the statistics of the result, not
as persisted, and is not collected in the result. With `allowUpdate`, a
record set back to new is counted as persisted.

## Simple example

Writes all records of a CSV file into the queue `contacts`:

```yaml
import:
  tasks:
    enqueueContacts:
      source:
        component: source.csv@1
        config:
          file: var/import/contacts.csv
      target:
        component: target.queue@1
        config:
          identifier: contacts
```

## Complex example

A set with two tasks. The first one reads an XML file, keeps only the needed
fields and writes them into the queue `products`; changed records are
enqueued again. The second task reads up to 500 items per run from the queue
and writes them into a database table:

```yaml
import:
  tasks:
    enqueueProducts:
      label: Read products
      source:
        component: source.xml@1
        config:
          file: var/import/products.xml
          element: product
      preProcessors:
        10:
          component: processor.value-rules@1
          config:
            rules:
              - rule: remove
                fields: ['@attributes', description]
      target:
        component: target.queue@1
        config:
          identifier: products
          allowUpdate: true
    importProducts:
      label: Write products
      source:
        component: source.queue@1
        config:
          identifier: products
          limit: 500
      target:
        component: target.database@1
        config:
          table: products
          key: [sku]
  sets:
    products:
      tasks: enqueueProducts, importProducts
```

See also the generated
[reference](../../Components.md#datatargetqueue).
