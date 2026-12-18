# Attachments

CakePHP plugin for storing uploaded files against registered owner records.

## Installation

```bash
composer require uskur/attachments
```

Load the plugin and attach the behavior to the owner table:

```php
$this->addBehavior('Uskur/Attachments.Attachments');
```

## What It Provides

- attachment rows stored in `attachments`
- behavior-driven owner integration via `hasMany('Attachments')`
- file and image delivery routes under `/attachments`
- optional S3-backed storage
- image resizing for previews and frontend delivery

## Usage

The behavior reads uploaded files from `attachment_uploads` by default and stores them
after the owning entity has been saved. It accepts PSR-7 uploaded files. Use the native request upload objects rather than
legacy upload arrays.

## Conventions

- Use the default `attachment_uploads` form field unless an established feature
  requires a different name. Configure `formFieldName` on the behavior when an
  exception is necessary instead of translating field names in a controller.
- Access attachments through the `Attachments` association created by the behavior.
  Load that association with the owner rather than issuing owner-specific attachment
  queries or recreating its `model` and `foreign_key` conditions.
- Let the behavior persist valid uploads in `afterSave()` once the owner has been
  saved. Owner controllers should save the owner entity; they should not call
  `addUpload()` themselves or identify newly created rows by filename, hash, or other
  synchronization logic.
- The plugin is append-oriented and supports multiple attachments by default. A
  feature that represents a single image may display the first associated attachment,
  but it must enforce the single-attachment rule explicitly.
- Remove an attachment through the `Attachments` table so its delete callbacks can
  clean up local and object-storage files. An owner-specific delete action is
  appropriate when the application needs owner-context authorization, user feedback,
  or mutation logging; it must still use the plugin table lifecycle and verify that
  the attachment belongs to that owner.
- The current upload behavior does not provide atomic single-file replacement.
  `replaceFile()` also deletes the existing attachment before saving its replacement.
  When a feature requires safe, reusable replacement semantics, implement and test
  that capability in this plugin rather than coordinating deletion, upload, and
  storage cleanup independently in each owner controller.
- Do not manipulate attachment paths, hashes, S3 objects, or stored files directly
  from owner controllers. Those concerns belong to the plugin's table callbacks and
  storage implementation.

## Routing

The plugin exposes:

- `/attachments/file/*`
- `/attachments/image/*`

SVG files requested through `/attachments/image/*` are streamed without rasterization
so their vector quality is preserved. Resize query parameters are not applied to SVGs;
the embedding image element should set the intended display dimensions. SVG image
responses include a restrictive content security policy and disable MIME sniffing.

JSON extensions are scoped to the plugin routes only. The package no longer registers a
global `Router::extensions()` hook.

## Storage

When plugin bootstrap is enabled, set both `ATTACHMENT_STORAGE` and
`ATTACHMENT_PATH` before loading the plugin. The mode is required, including
when upgrading from versions that inferred it from the S3 endpoint. Use an
absolute, writable directory dedicated to the database that owns the files.

- `local` stores files under `Attachment.path`, sharded by MD5 prefix. Leave
  all `ATTACHMENT_S3_*` settings unset.
- `s3` also uploads files to object storage and fetches missing local files
  on demand. Set `ATTACHMENT_S3_ENDPOINT`, `ATTACHMENT_S3_REGION`,
  `ATTACHMENT_S3_BUCKET`, `ATTACHMENT_S3_KEY` and `ATTACHMENT_S3_SECRET`.

Hosts that disable plugin bootstrap must provide the equivalent CakePHP
settings, including `Attachment.storage` and `Attachment.path`, themselves.

## Authorization and upgrades

See [the host integration guide](docs/authorization.md) for owner registration,
permissions, CSRF, writable fields, replacement, and retryable storage cleanup.

## Testing

The package suite uses CakePHP fixtures and the enclosing host application's test
bootstrap and migrations. Run from the host root:

```bash
ddev exec vendor/bin/phpunit -c vendor/uskur/attachments/phpunit.xml.dist
```

The configured test database must be named `test`. The host bootstrap must guard
that database before rebuilding its schema. Package tests use a generic owner
table and isolated temporary storage; S3 operations use the AWS SDK mock handler
and make no network requests. Host-specific permissions and routes belong in the
host application's suite.

## CakePHP compatibility notes

- event callbacks use `EventInterface`
- plugin routes use the CakePHP 4 route callback style
- the reverse owner association points at the actual owner table

## Deferred Work

- hosts must configure permissions for attachment owners; see the
  [authorization and storage upgrade guide](docs/authorization.md)
- template line-length warnings remain even though the package can be made `phpcs`
  error-clean
