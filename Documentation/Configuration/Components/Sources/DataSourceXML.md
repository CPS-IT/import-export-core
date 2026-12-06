# DataSourceXML

`CPSIT\ImportExportCore\File\DataSourceXML`

Identifier: `source.xml@1`

Role: data source (key `source` in the task)

Reads records from an XML file, one record per element. The record elements
are selected in one of two ways:

* `element`: the file is read element by element (`XMLReader`), so large
  files are not held in memory. Every element with this name is a record.
  Record elements must not be nested in each other; the content of a record
  element is not searched for further records.
* `expression`: the whole document is loaded and the record elements are
  selected with an XPath expression. Nodes that are not elements, e.g.
  attributes or text, are skipped.

Each record element is converted into an array:

* Attributes are in the field `@attributes` (local name => value), without
  namespace prefix. Attributes with the same local name in different
  namespaces, e.g. `xml:lang` and `lang`, collide: the last one in the
  element wins.
* Child elements are fields, named by their local name, without namespace
  prefix. An element with only text becomes a string, an empty element
  `''`. A repeated element becomes a list.
* Text next to attributes or child elements is kept in `@value`, trimmed,
  if it is not only whitespace. The text of an element with only text is
  not trimmed: `<title> News </title>` becomes `' News '`.
* CDATA sections are read as text.

Example: `<item id="5"><title>News</title><tag>a</tag><tag>b</tag></item>`
becomes `{'@attributes': {id: '5'}, title: 'News', tag: ['a', 'b']}`. With a
single `<tag>`, `tag` would be the string `'a'`. Name such elements in
`lists`, so that the field is a list in all records.

A name in `lists` applies on every level of the record, not only to direct
children of the record element: `<author><tag>x</tag></author>` gives
`author: {tag: ['x']}` with `lists: [tag]`. Each name in `lists` that is not
a child of the record element is added to the record as empty list, also if
elements of this name occur deeper in the record. In the example, the
record gets `tag: []` next to `author`.

The source is resumable: the cursor is the number of the last record read.
A resumed task reads the file from the beginning again and skips the records
up to the cursor. Checkpoints are only saved if the target is batch aware
and the processor has a checkpoint store.

libxml does not load files or URLs from the network while parsing, and
external entities are not substituted.

## When to use

* Importing data delivered as XML, e.g. an RSS feed or an export of another
  system.
* Large files: use `element`. Use `expression` if the records cannot be
  selected by their name alone, e.g. only the `item` elements below
  `channel`.

## Requirements

* PHP extensions `dom`, `libxml` and `xmlreader`.
* The default resource loader (`FileResourceLoader`) reads files relative to
  the working directory. Absolute paths, `..` and paths outside of the
  working directory are not allowed. For `url`, the application has to pass
  a loader that supports URLs, e.g. `HttpResourceLoader`, as constructor
  argument.
* Allowed file types of `file`: by default `xml`. The application can pass
  other types as constructor argument. Executable files are never allowed.

## Options

<!-- generated:options source.xml@1 -->

- `file` (string): Location of the file, passed to the resource loader of the application. With the default loader, a path relative to the working directory. Must not be empty.
- `url` (string): URL of the file. Requires a resource loader that supports URLs, e.g. `HttpResourceLoader`. Must not be empty.
- `element` (string): Name of the record elements, e.g. `item`, or `prefix:item`; the prefix must be defined in `namespaces`. Without prefix, elements of any namespace match. Record elements must not be nested in each other. Examples: `item`, `'atom:entry'`.
- `expression` (string): XPath expression selecting the record elements, e.g. `//channel/item`; other nodes it selects are skipped. Loads the whole document. Elements in a namespace, also in a default namespace, need a prefix of `namespaces`. Must not be empty or only whitespace; the expression itself is checked only when the records are read.
- `namespaces` (map): Namespaces for `element` and `expression`, prefix => URI. Prefixes start with a letter or `_` and contain letters, digits, `.`, `_` and `-`; URIs must not be empty.
- `lists` (list of strings): Local names of child elements that are always lists, so that a field has the same type in all records: also with one element, and an empty list if the record element has none. The names apply on all levels of the record.
- `recordNumberField` (string, not empty): Adds the number of the record (1 for the first) as this field, e.g. as source ID for the ID map.

Exactly one of `file` and `url` is required.

Exactly one of `element` and `expression` is required.

<!-- /generated:options -->

An invalid configuration throws an `InvalidConfigurationException` (code
1451659793) when the task is created.

## Messages and errors

All errors are thrown when the records are read.

| Exception | Code | When |
|---|---|---|
| `ParseException` | 1795200602 | The file is not well-formed XML or empty, or the XPath expression is not valid. With `element`, records before the error were already read and processed. |
| `InvalidConfigurationException` | 1795200801 | `file` has a type that is not allowed. |
| `MissingResourceException` | 1795200201 | The file does not exist or cannot be read, or the default loader got a `url`. |
| `MissingResourceException` | 1795200101 | The path is not allowed, e.g. absolute or outside of the working directory (default loader). |
| `UnexpectedValueException` | 1795200603 | The stored cursor is not a number. |

## Simple example

Reads every `product` element of the file:

```yaml
source:
  component: source.xml@1
  config:
    file: var/import/catalog.xml
    element: product
```

## Complex example

Reads the entries of an Atom feed. The feed uses a default namespace, so the
expression needs a prefix for it. `link` and `category` are always lists.
The record number is added as field `position`.

Elements with attributes or child elements become arrays, not strings:
`<author>` becomes `{name: ..., email: ...}`, and `<title type="text">`
becomes `{'@attributes': {type: text}, '@value': ...}`. `DataTargetDBAL`
accepts only scalar values and null (exception 1794700027 otherwise). The
pre-processors therefore replace `title` and `content` by their text and
remove the other arrays. A `title` without attributes is a string and is
kept as it is:

```yaml
import:
  tasks:
    feed:
      label: Entries of the partner feed
      idMap:
        namespace: feed
        sourceIdField: id
      source:
        component: source.xml@1
        config:
          file: var/import/partner-feed.xml
          expression: '/atom:feed/atom:entry[not(atom:category/@term = "internal")]'
          namespaces:
            atom: 'http://www.w3.org/2005/Atom'
          lists: [link, category]
          recordNumberField: position
      preProcessors:
        10:
          component: processor.implode-array@1
          config:
            fields:
              title:
                child: '@value'
              content:
                child: '@value'
        20:
          component: processor.value-rules@1
          config:
            rules:
              - rule: remove
                fields: [link, category, author]
      target:
        component: target.database@1
        config:
          table: feed_entries
          key: [id]
```

With `element: 'atom:entry'` instead of `expression`, the file would be read
element by element, but all entries would be records.

See also the generated
[reference](../../Components.md#datasourcexml).
