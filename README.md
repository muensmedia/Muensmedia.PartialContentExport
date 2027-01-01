# Muensmedia.PartialContentExport

Export a page or content element with everything below it from one Neos installation and import it into another,
without moving the whole site.

Version 2 is for **Neos ^9.2**.

Developed by [MÜNSMEDIA GmbH](https://muensmedia.de/) from Magdeburg.

## Installation

```bash
composer require muensmedia/partial-content-export:^2.0
```

## Export

```bash
./flow content:export /path/to/export --source 16e80b43-393b-42c6-8e1a-2f280640fbf0
```

Writes `content.json` and the assets to the directory. All language variants below the node are included.

| Option                 | Meaning                                                   |
|------------------------|-----------------------------------------------------------|
| `--source`             | Id of the node to export                                  |
| `--workspace`          | Workspace to read from, default `live`                    |
| `--content-repository` | Default `default`                                         |

## Import

```bash
./flow content:import /path/to/export
```

The content is written to a new workspace `import-<date>`. Check it in the backend, then publish or discard it.

Node ids are kept, so a later import of the same content can update it. Everything is checked before the first
write: node types, dimensions, parents and existing nodes.

| Option                 | Meaning                                                                        |
|------------------------|--------------------------------------------------------------------------------|
| `--workspace`          | Workspace to write to, created if missing                                      |
| `--target`             | Id of the parent node, if it differs from the source                           |
| `--on-conflict`        | `fail` (default) or `update` nodes which exist already                         |
| `--dry-run`            | Only check                                                                     |
| `--content-repository` | Default `default`                                                              |

## Backend module

Administrators find *Administration → Content transfer* in the backend.

![The import preview of an uploaded ZIP file: counts of pages, content elements, languages and assets, a check box to update existing nodes, the import button, and a tree of the nodes, each marked as new, changed or unchanged, the changed ones with the names of what differs](Documentation/content-transfer.png)

**Export:** choose a page, or enter the id of any node, and a workspace. The preview lists everything the export
holds. Download it as ZIP, TAR, TAR.GZ, JSON or JSON.GZ. Each format carries the content, all languages and the assets.

**Import:** upload one of these files. The format is detected from its content. The preview marks each node as new,
changed or unchanged and lists what would prevent the import. Nodes which exist already are only updated if you tick
the box. The content goes into a new workspace, to be published or discarded in the workspace module. Assets are added
to the media library right away.

The preview compares properties, references and visibility, not the order of nodes.

An upload can be as large as PHP (`upload_max_filesize`, `post_max_size`) and the web server allow. Its unpacked files
are limited to 512 MB, a JSON file to 64 MB as it is read into memory as a whole:

```yaml
Muensmedia:
  PartialContentExport:
    maximumUnpackedSize: 536870912
    maximumJsonSize: 67108864
```

ZIP, TAR and TAR.GZ hold the same files which `content:export` writes, so unpacked they can be imported with
`content:import`. JSON is `content.json` with the assets as base64 below `files`. A `content.json` written by
`content:export` can be uploaded as it is, without its assets.

The module needs `kiltau/module-ui`, which Composer installs with this package.

## Upgrading from Neos 8

Upgrade the installation with the migration of Neos (`site:exportLegacyData` and `site:importAll`). Version 2 does not
read the XML files of version 1.x.

## Use from PHP

`Muensmedia\PartialContentExport\TransferService` is the public API, for packages which bring their own export and
import:

```php
$warnings = $transferService->export($contentRepository, $workspaceName, $rootNodeAggregateIds, $directory);

$document = $transferService->read($directory);
$report = $transferService->import($contentRepository, $workspaceName, $document, $directory, update: true);
```

`import()` throws an `ImportException` with all `problems` before it writes anything.

## Limits

- The edit history is not transferred.
- A reference to a node outside the export needs that node on the target, otherwise it is dropped with a warning.
- The import is a series of commands, not one transaction. This is why it goes to a separate workspace. Assets and
  missing root nodes are created immediately, in live.
- Nodes removed at the source are not removed at the target.
- The target needs the node types of the source.
- A node which has a different parent in one language than in another is not handled.
- Dimension specializations (such as `de_CH` falling back to `de`) are not tested yet.
- Stored values are read back with the `PropertyConverter` of the content repository, which Neos marks as internal.
  A minor Neos update may break this.

## Tests

The functional tests need a functional testing setup of the Neos installation.

```bash
bin/phpunit -c Build/BuildEssentials/PhpUnit/UnitTests.xml DistributionPackages/Muensmedia.PartialContentExport/Tests/Unit
bin/phpunit -c Build/BuildEssentials/PhpUnit/FunctionalTests.xml DistributionPackages/Muensmedia.PartialContentExport/Tests/Functional
```

## License

See [License](LICENSE)
