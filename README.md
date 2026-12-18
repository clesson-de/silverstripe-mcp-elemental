# Silverstripe MCP Elemental Adapter

User guides:
[English](https://github.com/clesson-de/silverstripe-mcp/blob/main/docs/en/userguide.md#using-elemental-optional) ·
[Deutsch](https://github.com/clesson-de/silverstripe-mcp/blob/main/docs/de/userguide.md#elemental-optional-verwenden) ·
[Français](https://github.com/clesson-de/silverstripe-mcp/blob/main/docs/fr/userguide.md#utiliser-elemental-en-option) ·
[Italiano](https://github.com/clesson-de/silverstripe-mcp/blob/main/docs/it/userguide.md#usare-elemental-opzionalmente) ·
[Nederlands](https://github.com/clesson-de/silverstripe-mcp/blob/main/docs/nl/userguide.md#elemental-gebruiken-optioneel) ·
[Español](https://github.com/clesson-de/silverstripe-mcp/blob/main/docs/es/userguide.md#usar-elemental-opcionalmente)

## Overview

Pre-release optional adapter for creating/editing registered Draft elements,
discovering named page areas and atomic complete-set block reordering. Native
owner, type, area and element permissions remain mandatory.

## Compatibility

Supported PHP versions: 8.5 and newer.

Supported SilverStripe versions: 6.1 and newer (Framework constraint `^6.1`).
Elemental 6.x is required.

## Installation

Once released:

```sh
composer require clesson-de/silverstripe-mcp-elemental
```

Run `/dev/build?flush=all`. Elemental 6 is a direct dependency, not a dependency
of the core.

## Usage

Configure the permitted element types and page areas as described below, then
use the core MCP tools to create or update blocks. The `ext_elemental_areas`
tool discovers available areas; `ext_elemental_reorder` reorders a complete
area using its current revision.

## Development checks

Run `vendor/bin/silverstripe-codeguard check` to check project metadata,
documentation, configuration, files, and secrets. CodeGuard is installed as a
development dependency.

## Developer Documentation

Register each permitted concrete element type explicitly:

```yaml
Clesson\MCP\Service\ServerConfiguration:
  types:
    text_block:
      class: DNADesign\Elemental\Models\ElementContent
      adapter: Clesson\MCPElemental\Content\ElementAdapter
      reviewed_writes: true
      fields:
        Title:
          type: string
          readable: true
          writable: true
        HTML:
          type: string
          html: true
          readable: true
          writable: true
```

Expose the owning page separately through the core configuration, and declare
its approved named areas explicitly, for example:

```yaml
Clesson\MCP\Service\ServerConfiguration:
  types:
    page:
      class: Page
      elemental_areas:
        - ElementalArea
      # Include reviewed_writes and the field descriptors from the core example.
```

An absent/empty `elemental_areas` list exposes no areas. Creation uses
`cms_record_create` with `placement: {page_id: ..., area_id: ...}` and appends a
new block. Editing uses `cms_record_update` and its returned revision. Parent
changes, block transfer, arbitrary Sort writes and publishing are not offered.

The installed provider registers:

| Tool | `arguments` object |
|---|---|
| `ext_elemental_areas` | `page_type`, `page_id` |
| `ext_elemental_reorder` | `page_type`, `page_id`, `area_id`, `expected_revision`, `ids` |

An optional `locale` is separate from `arguments`. Area discovery returns named
areas, their registered blocks and an opaque area revision. Reordering requires
the complete unique block-ID set and the current area revision, validates every
block and saves all Sort changes in one gated Draft transaction.

Areas are resolved from actual page relationships rather than Elemental's
permissive orphan/owner-repair fallback. Invalid owner metadata and orphan areas
are refused without write-on-read repair. Shared areas are read-only and require
visibility of every owner. An area containing an unexposed/inaccessible block is
refused rather than allowing a blind reorder. Operations are bounded to 500
blocks per area and 100 distinct owners; larger shared ownership is refused.

With Fluent, explicitly localise page-area relationships and keep area ownership
distinct across persisted translations. Otherwise area writes are rejected.
The generic core adapter rejects Elemental records before creation hooks run.

Run the tests in the module directory with `composer install` and `vendor/bin/phpunit`
(in-memory SQLite). Contracts that go through the MCP core's locks need
MySQL/MariaDB and are skipped there; run these with the core's isolated native
harness with this adapter and Elemental installed. Production acceptance must include the
project's actual page extensions, localisation and custom element write hooks.

## License

BSD 3-Clause; see [LICENSE](LICENSE).
