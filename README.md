# laravel-attachments

Private, tenant-scoped file attachments for Laravel models. It covers validated uploads, signed downloads,
optional virus scanning, and S3 presigned uploads. Namespace `ElgiborSolution\Attachments`.

```php
$invoice->attach($request->file('pdf'), 'invoices');     // validated, stored privately
$invoice->attachments('invoices')->get();                // one indexed query
$url = app(AttachmentManager::class)->temporaryUrl($attachment);   // signed, 5 minutes
```

## Installation

```bash
composer require elgibor-solution/laravel-attachments
php artisan attachments:install      # publishes config/attachments.php, prints next steps
php artisan migrate
```

Requirements: PHP ^8.3 with `fileinfo`, Laravel 12 or 13, `elgibor-solution/laravel-support` ^1.1.
For S3-compatible disks also install `league/flysystem-aws-s3-v3`.

You can run `attachments:install` again safely: it keeps files you already published unless you pass `--force`,
and it never runs migrations. The migration (table `attachments`) is loaded automatically. To publish it instead,
run `vendor:publish --tag=attachments-migrations` and set `attachments.migrations` to `false`.

Add the trait to a model:

```php
use ElgiborSolution\Attachments\Concerns\HasAttachments;

class Invoice extends Model
{
    use HasAttachments;
}
```

## Configuration

`config/attachments.php`, key `attachments`:

| Key | Default | Meaning |
|---|---|---|
| `disk` | `local` (`ATTACHMENTS_DISK`) | Private disk. The package refuses the `public` disk and any disk with `visibility => public`, at boot and on every store. |
| `migrations` | `true` | Load the package migration. |
| `routes.enabled` | `true` (`ATTACHMENTS_ROUTES_ENABLED`) | Register the HTTP routes. |
| `routes.prefix` | `api/attachments` | Route prefix. |
| `routes.middleware` | `['api', 'auth:api']` | Upload, presign, complete and metadata routes. |
| `routes.download_middleware` | `['api', 'auth:api']` | The signed download route. A browser link sends no bearer token, so use a session guard here (`['web', 'auth']`) for plain `<a href>` links, or fetch the URL with the token. |
| `routes.upload` / `routes.presign` | `true` | Turn the upload API or the presigned flow off. |
| `permissions.create` | `Attachments.Files.Create` | Ability for the upload routes. |
| `tenant_attribute` | `tenant_id` | Model attribute holding the tenant key (see "Tenants" below). `null` = models carry no tenant. |
| `attachables` | `[]` | Models the upload API may target: `alias => Model::class`, or `alias => ['model' => Model::class, 'collections' => ['invoices']]` to limit the collections. Empty means the upload API accepts nothing. |
| `max_pending_presigns` | `20` | Unfinished presigned uploads one user may hold (`null` = no limit). It is counted without a lock, so simultaneous requests can exceed it by their number. |
| `url_ttl` | `300` (`ATTACHMENTS_URL_TTL`) | Lifetime of a download URL in seconds. |
| `redirect_ttl` | `60` (`ATTACHMENTS_REDIRECT_TTL`) | Lifetime of the S3 temporary URL a download redirects to. |
| `delivery` | `auto` (`ATTACHMENTS_DELIVERY`) | `auto` (S3 disks redirect, other disks stream), `stream`, `redirect`, `x-accel-redirect`, `x-sendfile`. Inline previews always stream through PHP. |
| `x_accel_prefix` | `/protected-attachments` | Internal nginx location that maps to the disk root. |
| `dedupe` | `false` | Store a file once per tenant when its content (sha256) repeats. |
| `scanner` | `null` (`ATTACHMENTS_SCANNER`) | `null` (no scan), `clamav`, or a class implementing `Scanning\Scanner`. |
| `clamav.socket` | `unix:///var/run/clamav/clamd.ctl` | Or `tcp://host:3310`. |
| `queue.connection` / `queue.name` | `null` | Where scan jobs run. |
| `denied_mimes` | SVG, HTML, XML, JS, PHP, shell, executables | Never accepted. The only exception is SVG with `allow_svg`. |
| `defaults` | PDF, JPEG, PNG, WebP; 10 MB; 40 Mpx | Rules for collections that are not listed. |
| `collections.<name>` | | Per-collection `mimes`, `max_size` (bytes), `max_files`, `max_pixels`, `allow_svg`. |

```php
'collections' => [
    'invoices' => ['mimes' => ['application/pdf'], 'max_size' => 5 * 1024 * 1024, 'max_files' => 10],
    'logos' => ['mimes' => ['image/png'], 'allow_svg' => true],
],
```

### Using it from PHP

- `$model->attach(UploadedFile|string $path|resource $stream, string $collection = 'default', ?string $name = null, ?string $tenant = null): Attachment`
  - A `string` is a local path. It must come from your code, never from request input.
  - For streams, pass `$name`: the package checks the extension against the sniffed type, and adds the right
    extension when the name has none.
- `$model->attachments(?string $collection)` is a relation, so `with('attachments')` eager-loads it.
- `$model->firstAttachment(?string $collection)`, `$model->detach($attachmentOrId)` (soft delete) and
  `$model->purge($attachmentOrId)` (removes the row and the file).
- `AttachmentManager::temporaryUrl($attachment, bool $inline = false, ?int $ttl = null)` returns a signed download URL.
- `$attachment->readStream()` returns a stream of a file that has been scanned clean. It does **not** check the
  tenant or the Gate, so do that first.
- `$attachment->isDownloadable()` and `Attachment::STATUS_PENDING|STATUS_CLEAN|STATUS_INFECTED` give the status.
- Validation failures throw `Exceptions\AttachmentRejected` (HTTP 422, code `ATTACHMENT_REJECTED`). Downloads of a
  file that is not clean throw `Exceptions\AttachmentNotAvailable` (HTTP 423, code `ATTACHMENT_NOT_AVAILABLE`).
- Tenants: see below.

### Tenants

`attach()` stores the attachment in this tenant, in this order:

1. the `$tenant` argument;
2. `TenantResolver::current()` (the request's tenant, or `runAs()`);
3. the model's `tenant_attribute` (`tenant_id`), so a job that forgot `runAs()` still files it under the model's
   tenant instead of none.

When the model has a tenant and the resolved tenant differs, `attach()` throws `Exceptions\TenantMismatch` (403).
A model loaded without its tenant column (`select()`) has the value read from the database first.
The upload API answers 404 for a target model of another tenant.

### HTTP API

Machine-readable spec: [`docs/openapi.json`](docs/openapi.json). It is OpenAPI 3.1, generated by
`composer openapi`, and each operation lists its required permission in `x-permission`. Paths use the default
prefix. Routes behind disabled flags do not exist at runtime.

| Method and path | Authorization |
|---|---|
| `POST api/attachments` (multipart: `file`, `attachable_type`, `attachable_id`, `collection`, `name`) | `Attachments.Files.Create` + Gate `attachments.create` |
| `POST api/attachments/presign` (`attachable_type`, `attachable_id`, `collection`, `name`, `size`) | `Attachments.Files.Create` + Gate `attachments.create` |
| `POST api/attachments/{id}/complete` | `Attachments.Files.Create`, same tenant, the uploader only |
| `GET api/attachments/{id}` (metadata + `download_url`) | same tenant + Gate `attachments.view` |
| `GET api/attachments/{id}/download?expires&signature[&inline=1]` | valid signature + same tenant + Gate `attachments.view` |

With `ELGIBOR_RESPONSE_ENVELOPE=false` (the default), JSON bodies are the plain object, for example
`{"id": "01J...", "mime": "application/pdf", ..., "download_url": "https://..."}`. With `true`, they come wrapped as
`{"status": 200, "message": "OK", "data": {...}, "errors": null}`, and errors use the envelope with `code`
(`ATTACHMENT_REJECTED`, `ATTACHMENT_NOT_AVAILABLE`). Downloads are never wrapped.

Presigned flow:

1. `presign` creates a pending row and returns `{id, upload: {method, url, headers, fields}, expires_at}`. The
   upload goes to a staging key under `_incoming/`, never to the final key.
   - S3 disks: `method: "POST"`. Send a multipart form with every entry of `fields` and then the `file` part.
     The signed policy fixes the key and the exact byte size, so S3 itself refuses other sizes.
   - Other disks that support temporary upload URLs: `method: "PUT"` with `headers`.
2. The client uploads the file.
3. `complete` streams the staged object, checks its size against the declared one, sniffs the type and hashes it,
   then writes it to the final key and deletes the staged object. The checks apply to the copy, so writing to the
   staging key again later changes nothing. If any check fails, the staged object and the row are deleted.
   Calling `complete` again returns the finished attachment; concurrent calls are serialized by a row lock.

`max_files` is checked again in `complete`, under the same parent-row lock as direct uploads, so presigned uploads
cannot overfill a collection.

Unfinished uploads expire after a day through `attachments:prune`. It also lists `_incoming/` and deletes staged
objects older than `url_ttl` that no unfinished upload still needs. Add an S3 lifecycle rule on the `_incoming/`
prefix (for example, expire after 2 days) as a second line of defence.

### Download authorization (`attachments.view`)

Every download is authorized again: the signature, the tenant (through `TenantResolver`) and the Gate. **The
default is to deny until your app defines the Gate.** This choice is deliberate. The package cannot know your
access model, and an "uploader only" default would keep giving files to users who have since lost access to the
record they belong to. A `Gate::before` super-admin rule alone does not open downloads either. Define it next to
your policies:

```php
Gate::define('attachments.view', fn (User $user, Attachment $a) => $user->can('view', $a->attachable));
Gate::define('attachments.create', fn (User $user, Model $target, string $collection) =>
    $user->can('update', $target) && ($collection !== 'contracts' || $user->can('manage-contracts')));
```

The tenant check runs before the Gate, so a file from another tenant always answers 404.

### Security notes

- **Content type:** the type comes from the file's content (libmagic), never from the client or the extension.
  The extension must match the detected type.
- **Denied types:** content that libmagic identifies as SVG, HTML, XML, scripts or executables is refused unless
  you opt in, and an allowed SVG is always served as a download.
- **Text and archives:** allowing `text/plain` accepts any text, including markup that libmagic does not
  recognise as HTML or SVG (for example after a long prefix). Such files are still served with `nosniff` and as
  downloads, so browsers do not render them. Office documents and other zip-based formats are detected less
  reliably. Allowing `application/zip` accepts every zip, including Java archives and zipped HTML.
- **Image limits:** the package reads image dimensions from the header and enforces `max_pixels`, which protects
  against decompression bombs.
- **Storage paths:** a path is `{tenant}/{yyyy}/{mm}/{ulid}`. It never contains the client's file name. Tenant
  keys with other characters, or starting with `_` (reserved for `_` and `_incoming/`), are hashed into the path. Download names are stripped of path, control and
  bidirectional-override characters, and sent as an RFC 5987 `filename*`.
- **Response headers:** every download sends `X-Content-Type-Options: nosniff` and `Cache-Control: private,
  no-store`. Inline display applies only to images and PDFs, and sends `Content-Security-Policy: sandbox`.
- **S3 redirects:** downloads redirect to a short-lived (`redirect_ttl`, 60 s) presigned URL that carries the
  content type and an `attachment` disposition. S3 cannot add `nosniff` or a CSP, so inline previews always
  stream through PHP with both headers.
- **Signed URLs:** the package's download URLs cover the id and the `inline` flag, expire, and need an
  authorized session in the same tenant. The S3 URL a download redirects to works for anyone who holds it,
  until it expires, so keep `redirect_ttl` short.
- **Scanning:** when a scanner is on, files stay `pending` until the queued scan finishes, and only `clean`
  files are served. A scanner error retries the job; it never marks a file clean.
- **Upload API:** the upload API only targets models listed in `attachables` (optionally with their allowed
  collections) that belong to the current tenant. It also needs the permission and the `attachments.create`
  Gate, which receives the collection.
- **`max_files` under concurrency:** the count and the insert run while the parent row is locked. When the parent
  model uses a different database connection than the `attachments` table, that lock cannot be taken in the same
  transaction, and concurrent uploads may exceed `max_files`. Keep both tables on one connection when the limit
  matters.
- **Labels:** file names are stored as plain text. Escape them when you render them.

### Scanning

Set `ATTACHMENTS_SCANNER=clamav` and point `ATTACHMENTS_CLAMAV_SOCKET` at clamd, then run a queue worker. Files
are streamed to clamd in chunks (INSTREAM). After a signature update, run
`php artisan attachments:rescan --status=clean` (`pending|clean|infected|all`).

- Set clamd's `StreamMaxLength` to at least your largest `max_size`. A larger file is answered with a size
  error, and it stays `pending`.
- When clamd is down, the file stays `pending` and is never served, and the error is logged. On the `sync`
  queue the upload still succeeds. Once the job runs out of retries, `failed()` logs it; queue it again with
  `attachments:rescan`.

### Maintenance

Schedule `attachments:prune`. It purges, with their files:

- attachments soft-deleted more than `--days=30` days ago;
- presigned uploads that were never completed after a day;
- attachments whose model no longer exists, created more than `--older-than=7` days ago. Soft-deleted models
  and rows hidden by global scopes count as existing, and types it cannot resolve are skipped. `--no-orphans`
  skips this step.

`--pretend` only counts. With database-per-tenant tenancy, run it inside each tenant (for example with
`tenants:run`), never only in the central context: there the tenants' models do not exist, so every attachment
would look orphaned.

## Permissions

| Ability | Allows |
|---|---|
| `Attachments.Files.Create` | `POST api/attachments`, `presign`, `complete` |

Create it with `php artisan authentication:sync-permissions` (laravel-authentication), or define a Gate.
The app Gates `attachments.view` and `attachments.create` (above) are not permissions. They deny until defined.

## Events

| Event | When |
|---|---|
| `Events\AttachmentStored` (`$attachment`) | A file was stored (`clean`, or `pending` with a scanner) |
| `Events\AttachmentScanned` (`$attachment`) | The scan found it clean |
| `Events\AttachmentInfected` (`$attachment`, `$signature`) | The scan found malware; it is never served |
| `Events\AttachmentDeleted` (`$attachment`, `$purged`) | `detach()` (`false`) or `purge()` / prune (`true`) |

## Testing

`AttachmentsFake` swaps the disk for `Storage::fake()` and records what is stored and downloaded. Validation,
tenancy, events and download headers still run the real code.

```php
use ElgiborSolution\Attachments\Testing\AttachmentsFake;

$fake = AttachmentsFake::fake();
Gate::define('attachments.view', fn () => true);

$invoice->attach(UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\n..."), 'invoices');
$fake->assertStored('invoices');

$this->actingAs($user, 'api')->get(app(AttachmentManager::class)->temporaryUrl($invoice->firstAttachment()))->assertOk();
$fake->assertDownloaded($invoice->firstAttachment());
```

The fake throws outside the `testing` environment. `UploadedFile::fake()->create()` makes empty or zero-filled
files, which content sniffing rejects. Use `createWithContent()` with real file bytes instead.

## Performance

- Listing a model's attachments is one query on the index `(attachable_type, attachable_id, collection)`, and
  `with('attachments')` adds a single query for any number of models (tests assert both).
- Uploads, hashing, completing presigned uploads and scanning all stream in chunks. Type sniffing reads only the
  first 256 KB.
- Local downloads stream in 64 KB chunks. S3 downloads redirect, so PHP serves no bytes.

Benchmark (`composer bench`) on 1.0.0: Intel Xeon Gold 6138 @ 2.0 GHz (2 vCPU VM, 1-minute load average below 2),
PHP 8.4, SQLite, local disk, in-process Testbench kernel.

| Measure | p50 | p95 |
|---|---|---|
| Upload a 10 MB file (sniff + sha256 + write) | 73 ms (136 MB/s) | 101 ms |
| Peak extra memory during a 10 MB upload | +0.8 MB | |
| Download time-to-first-byte, local stream (10 MB file) | 1.5 ms | 2.7 ms |
| Download time-to-first-byte, S3 redirect (302 to presigned URL) | 2.0 ms | 2.8 ms |

Median of 3 runs; 10 uploads and 200 downloads per run. The time-to-first-byte figures include routing, authentication, the tenant and Gate checks and the attachment
lookup.

## Upgrading

1.0.0 is the first release. See [UPGRADE.md](UPGRADE.md).

## License

Apache-2.0. See [LICENSE](LICENSE).
