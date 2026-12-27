# elgibor-solution/laravel-attachments

Private, tenant-scoped file attachments for Eloquent models. Namespace `ElgiborSolution\Attachments`.

## Install

```bash
composer require elgibor-solution/laravel-attachments
php artisan attachments:install && php artisan migrate
```

- Provider `AttachmentsServiceProvider` (auto-discovered). Migration auto-loaded (table `attachments`), publish tag
  `attachments-migrations`; config tag `attachments-config`.
- Requires `elgibor-solution/laravel-support` ^1.1 (routes, envelope, tenancy, install helpers).

## Public API

| Class | Purpose |
|---|---|
| `Concerns\HasAttachments` | `attach(UploadedFile\|string $path\|resource $stream, string $collection = 'default', ?string $name = null, ?string $tenant = null): Attachment` (tenant: arg, else `current()`, else model `tenant_attribute`; mismatch → `TenantMismatch`), `attachments(?string $collection = null): AttachmentsRelation`, `firstAttachment(?string $collection = null): ?Attachment`, `detach(Attachment\|string)`, `purge(Attachment\|string)` |
| `Models\Attachment` | ULID `id`, `tenant_id`, morph `attachable_type`/`attachable_id` (string), `collection`, `disk`, `path`, `original_name`, `mime`, `size`, `sha256`, `uploaded_by`, `status`, `meta`, soft deletes. `STATUS_PENDING\|CLEAN\|INFECTED`, `isDownloadable()`, `awaitingUpload()`, `readStream()` (clean only; no tenant/Gate check) |
| `AttachmentManager` (singleton) | `store()`, `presign()`, `complete()`, `temporaryUrl(Attachment, bool $inline = false, ?int $ttl = null)`, `response(Attachment, bool $inline)`, `scan()`, `detach()`, `purge()`, `rules($collection)`, `path($tenant, $id)`, static `publicDiskProblem($disk)` |
| `Scanning\Scanner` | `scan(resource): ?string` (signature or null; `ScannerException` = no verdict). `NullScanner`, `ClamAvScanner` (clamd INSTREAM) |
| `Jobs\ScanAttachment` | Queued scan (5 tries) |
| `Exceptions\AttachmentRejected` (422 `ATTACHMENT_REJECTED`), `AttachmentNotAvailable` (423 `ATTACHMENT_NOT_AVAILABLE`) | `HttpException` + `ApiException` |
| `Testing\AttachmentsFake` | `fake()`, `assertStored(?string\|callable, int $times = 1)`, `assertNothingStored()`, `assertDownloaded(Attachment\|string\|callable\|null)`, `assertNothingDownloaded()` |

Routes (`PackageRoutes::api('attachments')`, prefix `api/attachments`; spec in `docs/openapi.json`):
`POST /` (upload, `can:Attachments.Files.Create` + Gate `attachments.create`), `POST presign`, `POST {id}/complete`
(uploader only), `GET {id}` (Gate `attachments.view`), `GET {id}/download` (signed + `download_middleware` + tenant +
Gate `attachments.view`).

## Config

`config/attachments.php`: `disk`, `migrations`, `routes.{enabled,prefix,middleware,download_middleware,upload,presign}`,
`permissions.create`, `tenant_attribute`, `attachables` (class or `[model, collections]`), `max_pending_presigns`, `url_ttl`, `redirect_ttl`, `delivery`, `x_accel_prefix`, `dedupe`, `scanner`, `clamav.*`, `queue.*`,
`denied_mimes`, `defaults`, `collections.<name>.{mimes,max_size,max_files,max_pixels,allow_svg}`.

## Permissions

`Attachments.Files.Create`. App Gates `attachments.view` ($user, Attachment) and `attachments.create` ($user, Model,
collection) deny until defined (checked with `Gate::has` first, so a `Gate::before` alone does not allow).

## Events

`AttachmentStored`, `AttachmentScanned`, `AttachmentInfected` (+ `$signature`), `AttachmentDeleted` (+ `$purged`).

## Testing in apps

`AttachmentsFake::fake()` (Storage::fake on the configured disk, records stores/downloads); use
`UploadedFile::fake()->createWithContent()` with real bytes (sniffing rejects empty files). Define
`attachments.view` in the test. Tenancy: `actingAs($user, 'api')` with the user's tenant attribute, or `runAs()`.

## Invariants (do not break)

- Type = libmagic on the first 256 KB, never client type/extension; extension must match; `denied_mimes` wins over
  collection `mimes`; SVG only with `allow_svg` and never inline.
- Path `{tenant|_|h-<hash>}/{Y}/{m}/{ulid}`: no client text. Public disks refused (boot via `LegacyConfig::raise`, and
  on every store).
- Download: signature, then tenant (`TenantResolver::current()` must equal `tenant_id`, else 404), then Gate (403),
  then status `clean` (423). `nosniff` always; CSP `sandbox` on inline; attachment disposition by default.
- Presigned uploads target `_incoming/{tenant}/{ulid}` (S3: POST policy pinning key + size); `complete` validates
  the copied bytes and writes the final key itself (row-locked, idempotent). The final key is never client-writable.
- Inline responses always stream through PHP (nosniff + CSP sandbox); redirects only for attachment disposition.
- Never read a whole file into memory: spool/hash/scan/stream in chunks. Listing = one indexed query; eager load = +1.
- Scanner errors never mark a file clean.

## Working on this repo

- `composer test` (Testbench; `tests/TestCase.php`; `TEST_DB_DRIVER=mysql|pgsql` for a real DB; `S3_TEST_ENDPOINT`
  for `tests/S3Test.php` against real S3, `CLAMAV_SOCKET` (+ `CLAMAV_STREAM_MAX`) for real clamd; CI job `integrations`), `composer analyse`
  (PHPStan level 8, no baseline), `composer lint` (README headings + money lint), `composer bench` (performance
  group, numbers in README), `composer validate --strict`, `composer audit`.
- `composer openapi` regenerates `docs/openapi.json` (dedoc/scramble via Testbench, `tools/openapi.php`);
  `composer openapi:check` fails if it is stale (CI, PHP 8.4/Laravel 13 cell). Rerun after changing routes,
  controllers, validation rules or models.
- CI: PHP 8.3/8.4 × Laravel 12/13, plus MySQL 8.4 and PostgreSQL 16 jobs.
- CHANGELOG (Keep a Changelog), SemVer, tags without prefix.
