# DataTargetQueue

`CPSIT\ImportExportCore\Persistence\DataTargetQueue`

Role: data target (key `target` in the task)

Writes records into a queue. Another task reads them with
[DataSourceQueue](../../Components.md#datasourcequeue), e.g. in portions per
scheduler run. See [Queue](../../../Developer/Persistence.md#queue).

Each record becomes a queue item with the status new. The item is identified
by a checksum of the queue name and the record, encoded as JSON
(`QueueItem::checksum()`). The order of the fields is part of the checksum.
If an item with the same checksum is already in the queue, the record is
skipped. With `allowUpdate`, the existing item is set back to new instead,
whatever its status (new, processing, finished or failed), so it is
processed again.

The record is written to the queue repository at once; the target has no
transaction and does nothing at the end of the task.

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

| Name | Type | Default | Required | Description |
|---|---|---|---|---|
| `identifier` | string | | yes | Name of the queue. Must not be empty. |
| `allowUpdate` | bool | `false` | no | Records already in the queue are set back to new instead of being skipped. |

`identifier` is an option in `config`, not the key `identifier` next to
`class`. An invalid configuration throws an `InvalidConfigurationException`
(code 1451659793) when the task is created.

Errors while records are written:

| Exception | Code | When |
|---|---|---|
| `UnexpectedValueException` | 1794400111 | The record is not an array, e.g. a converter returned an object. |
| `JsonException` | | The record cannot be encoded as JSON, e.g. a string that is not valid UTF-8. |

A skipped record is counted as persisted in the statistics of the result,
like a record that was added.

## Simple example

Writes all records of a CSV file into the queue `contacts`:

```yaml
import:
  tasks:
    enqueueContacts:
      source:
        class: CPSIT\ImportExportCore\File\DataSourceCSV
        config:
          file: var/import/contacts.csv
      target:
        class: CPSIT\ImportExportCore\Persistence\DataTargetQueue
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
        class: CPSIT\ImportExportCore\File\DataSourceXML
        config:
          file: var/import/products.xml
          element: product
      preProcessors:
        10:
          class: CPSIT\ImportExportCore\Processor\ValueRulesPreProcessor
          config:
            rules:
              - rule: remove
                fields: ['@attributes', description]
      target:
        class: CPSIT\ImportExportCore\Persistence\DataTargetQueue
        config:
          identifier: products
          allowUpdate: true
    importProducts:
      label: Write products
      source:
        class: CPSIT\ImportExportCore\Persistence\DataSourceQueue
        config:
          identifier: products
          limit: 500
      target:
        class: CPSIT\ImportExportCore\Dbal\DataTargetDBAL
        config:
          table: products
          key: [sku]
  sets:
    products:
      tasks: enqueueProducts, importProducts
```

See the options in the generated
[reference](../../Components.md#datatargetqueue).
