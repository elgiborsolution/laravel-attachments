# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow [SemVer](https://semver.org/).

## [1.0.0] - 2026-12-27

### Added

- `Attachment` model (ULID ids, soft deletes, tenant column) and the `HasAttachments` trait: `attach()` (uploaded
  file, local path or stream), `attachments($collection)`, `firstAttachment()`, `detach()`, `purge()`.
- Per-collection validation: content-sniffed type allow-list cross-checked with the extension, size, file count
  and image pixel limits; a global deny list (SVG only by opt-in, served as a download).
- Private storage under `{tenant}/{yyyy}/{mm}/{ulid}`; public disks are refused; optional sha256 dedupe per tenant.
- Signed, expiring downloads re-authorized on every request (tenant + Gate `attachments.view`); stream, S3
  redirect, `X-Accel-Redirect` and `X-Sendfile` delivery.
- Upload API (`POST {prefix}`) and S3 presigned upload flow (`presign` / `complete`), permission
  `Attachments.Files.Create` plus Gate `attachments.create`.
- `Scanner` contract with `NullScanner` and `ClamAvScanner` (clamd INSTREAM), queued `ScanAttachment` job.
- Events `AttachmentStored`, `AttachmentScanned`, `AttachmentInfected`, `AttachmentDeleted`.
- Commands `attachments:install`, `attachments:prune`, `attachments:rescan`.
- `Testing\AttachmentsFake` with `assertStored()`, `assertDownloaded()`.
- OpenAPI spec `docs/openapi.json` (`composer openapi`, `composer openapi:check`).
- Presigned uploads go to a staging key (`_incoming/`); `complete` validates the copy, writes the final key and
  deletes the staged object, idempotently under a row lock. S3 disks use a presigned POST whose policy fixes the
  key and byte size.
- `attach(..., ?string $tenant)`, config `tenant_attribute`, `Exceptions\TenantMismatch`; the upload API only
  targets models of the current tenant; per-attachable `collections`; `max_pending_presigns`.
- Inline previews always stream through PHP; config `redirect_ttl` (60 s) for S3 redirects.
- `attachments:prune --older-than --pretend`; scan job `failed()` hook; index on `deleted_at`.
- `complete` re-checks `max_files` under the parent-row lock; prune deletes stale unreferenced `_incoming/`
  objects; tenant keys starting with `_` are hashed in paths; partially loaded models read their tenant column.
