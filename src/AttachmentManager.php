<?php

namespace ElgiborSolution\Attachments;

use ElgiborSolution\Attachments\Events\AttachmentDeleted;
use ElgiborSolution\Attachments\Events\AttachmentInfected;
use ElgiborSolution\Attachments\Events\AttachmentScanned;
use ElgiborSolution\Attachments\Events\AttachmentStored;
use ElgiborSolution\Attachments\Exceptions\AttachmentNotAvailable;
use ElgiborSolution\Attachments\Exceptions\AttachmentRejected;
use ElgiborSolution\Attachments\Exceptions\TenantMismatch;
use ElgiborSolution\Attachments\Jobs\ScanAttachment;
use ElgiborSolution\Attachments\Models\Attachment;
use ElgiborSolution\Attachments\Scanning\NullScanner;
use ElgiborSolution\Attachments\Scanning\Scanner;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Aws\S3\PostObjectV4;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use LogicException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Mime\MimeTypes;

/**
 * Stores, validates, scans and serves attachments. Bound as a singleton; AttachmentsFake replaces it in tests.
 * Files are never read whole into memory: copies, hashes and scans stream in chunks.
 */
class AttachmentManager
{
    public const SVG = 'image/svg+xml';

    private const CHUNK = 1048576;

    private const SNIFF_BYTES = 262144;

    public function __construct(protected Container $app) {}

    /**
     * @param  UploadedFile|string|resource  $file  a local path must come from your code, never from user input
     * @param  string|null  $tenant  tenant key; default TenantResolver::current(), then the model's tenant attribute
     *
     * @throws AttachmentRejected
     * @throws TenantMismatch when the model belongs to another tenant than the resolved one
     */
    public function store(Model $model, $file, string $collection = 'default', ?string $name = null, ?string $uploadedBy = null, ?string $tenant = null): Attachment
    {
        $disk = $this->assertPrivateDisk();
        $rules = $this->rules($collection);
        $tenant = $this->tenantFor($model, $tenant);
        [$local, $temporary, $clientName] = $this->localCopy($file, $rules['max_size']);
        $written = null;

        try {
            $size = (int) filesize($local);
            $this->checkSize($size, $rules['max_size']);
            [$mime, $name] = $this->inspect($local, $name ?? $clientName, $rules);
            $this->checkCount($model, $collection, $rules['max_files']);

            $sha256 = (string) hash_file('sha256', $local);
            $id = (string) Str::ulid();
            $row = [
                'id' => $id,
                'tenant_id' => $tenant,
                'attachable_type' => $model->getMorphClass(),
                'attachable_id' => (string) $model->getKey(),
                'collection' => $collection,
                'disk' => $disk,
                'original_name' => $name,
                'mime' => $mime,
                'size' => $size,
                'sha256' => $sha256,
                'uploaded_by' => $uploadedBy ?? $this->userId(),
                'status' => $this->scanning() ? Attachment::STATUS_PENDING : Attachment::STATUS_CLEAN,
            ];

            $attachment = config('attachments.dedupe') ? $this->createDeduplicated($row, $model, $rules['max_files']) : null;
            if ($attachment === null) {
                $written = $row['path'] = $this->path($tenant, $id);
                $this->write($disk, $written, $local);
                $attachment = $this->createCounted($row, $model, $rules['max_files']) ?? throw new \LogicException('Attachment not created.');
            }
        } catch (\Throwable $e) {
            if ($written !== null) {
                Storage::disk($disk)->delete($written);
            }
            throw $e;
        } finally {
            if ($temporary) {
                @unlink($local);
            }
        }

        $this->stored($attachment);

        return $attachment;
    }

    /**
     * Start a direct-to-S3 upload: a pending row and an upload target for a STAGING key (`_incoming/...`).
     * The final key is never client-writable: complete() validates the staged object and copies it.
     * S3 disks get a presigned POST whose policy fixes the exact byte size; other disks a presigned PUT.
     *
     * @return array{attachment: Attachment, method: string, url: string, headers: array<string, mixed>, fields: array<string, string>, expires_at: string}
     */
    public function presign(Model $model, string $collection, string $name, int $size, ?string $uploadedBy = null, ?string $tenant = null): array
    {
        $disk = $this->assertPrivateDisk();
        $adapter = Storage::disk($disk);
        $post = $adapter instanceof AwsS3V3Adapter;
        if (! $post && ! $adapter->providesTemporaryUploadUrls()) {
            throw new AttachmentRejected('Presigned uploads are not supported by the attachments disk.');
        }
        $rules = $this->rules($collection);
        $this->checkSize($size, $rules['max_size']);
        $name = $this->safeName($name);
        $tenant = $this->tenantFor($model, $tenant);
        $this->checkCount($model, $collection, $rules['max_files']);
        $uploadedBy ??= $this->userId();
        $this->checkPendingPresigns($uploadedBy);

        $id = (string) Str::ulid();
        $staging = '_incoming/'.$this->tenantSegment($tenant).'/'.$id;
        $expires = now()->addSeconds($this->ttl());

        if ($post) {
            $config = $adapter->getConfig();
            $form = new PostObjectV4($adapter->getClient(), (string) $config['bucket'], ['key' => $adapter->path($staging)], [
                ['bucket' => (string) $config['bucket']],
                ['eq', '$key', $adapter->path($staging)],
                ['content-length-range', $size, $size],
            ], '+'.$this->ttl().' seconds');
            $upload = ['method' => 'POST', 'url' => (string) $form->getFormAttributes()['action'], 'headers' => [], 'fields' => $form->getFormInputs()];
        } else {
            $put = $adapter->temporaryUploadUrl($staging, $expires);
            $upload = ['method' => 'PUT', 'url' => (string) $put['url'], 'headers' => (array) $put['headers'], 'fields' => []];
        }

        $attachment = Attachment::query()->create([
            'id' => $id,
            'tenant_id' => $tenant,
            'attachable_type' => $model->getMorphClass(),
            'attachable_id' => (string) $model->getKey(),
            'collection' => $collection,
            'disk' => $disk,
            'path' => $this->path($tenant, $id),
            'original_name' => $name,
            'uploaded_by' => $uploadedBy,
            'status' => Attachment::STATUS_PENDING,
            'meta' => ['awaiting_upload' => true, 'expected_size' => $size, 'staging' => $staging],
        ]);

        return ['attachment' => $attachment] + $upload + ['expires_at' => $expires->toIso8601String()];
    }

    /**
     * Finish a presigned upload: stream the staged object, check size, sniff, hash, write it to the final key and
     * delete the staging object. Idempotent (a completed upload is returned as is) and serialized by a row lock.
     * A rejected upload is deleted with its row.
     *
     * @throws AttachmentRejected
     */
    public function complete(Attachment $attachment): Attachment
    {
        $local = null;
        $written = null;
        $staging = null;
        $storage = Storage::disk($attachment->disk);

        try {
            $result = DB::connection($attachment->getConnectionName())->transaction(function () use ($attachment, $storage, &$local, &$written, &$staging) {
                // lock order as in createCounted(): parent row, then the attachment row, then count
                $rules = $this->rules($attachment->collection);
                $parent = $rules['max_files'] !== null ? $this->lockParentOf($attachment) : null;
                $locked = Attachment::query()->whereKey($attachment->getKey())->lockForUpdate()->first();
                if ($locked === null) {
                    throw new AttachmentRejected('The upload was not found.');
                }
                if (! $locked->awaitingUpload()) {
                    return [$locked, false]; // already completed: idempotent
                }
                $staging = is_string($locked->meta['staging'] ?? null) && $locked->meta['staging'] !== '' ? $locked->meta['staging'] : null;
                if ($parent !== null) {
                    $this->checkCount($parent, $locked->collection, $rules['max_files']);
                }
                if ($staging === null || ! $storage->exists($staging)) {
                    $staging = null;
                    throw new AttachmentRejected('The uploaded file was not found.');
                }
                $size = $storage->size($staging);
                $this->checkSize($size, $rules['max_size']);
                if ($size !== (int) ($locked->meta['expected_size'] ?? -1)) {
                    throw new AttachmentRejected('The uploaded file size does not match the declared size.');
                }
                $stream = $storage->readStream($staging);
                if (! is_resource($stream)) {
                    throw new AttachmentRejected('The uploaded file was not found.');
                }
                try {
                    [$local] = $this->spool($stream, $rules['max_size']);
                } finally {
                    fclose($stream);
                }
                [$mime, $name] = $this->inspect($local, $locked->original_name, $rules);
                // validate the bytes we copied, never the staging key again: the client can still write to it
                $this->write($locked->disk, $written = $locked->path, $local);

                $locked->forceFill([
                    'mime' => $mime,
                    'size' => $size,
                    'original_name' => $name,
                    'sha256' => hash_file('sha256', $local),
                    'status' => $this->scanning() ? Attachment::STATUS_PENDING : Attachment::STATUS_CLEAN,
                    'meta' => null,
                ])->save();

                return [$locked, true];
            });
        } catch (\Throwable $e) {
            if ($written !== null) {
                $storage->delete($written);
            }
            if ($e instanceof AttachmentRejected) {
                if ($staging !== null) {
                    $storage->delete($staging);
                }
                Attachment::query()->whereKey($attachment->getKey())->forceDelete();
            }
            throw $e;
        } finally {
            if ($local !== null) {
                @unlink($local);
            }
        }

        [$completed, $fresh] = $result;
        if ($fresh) {
            $storage->delete((string) $staging);
            $this->stored($completed);
        }

        return $completed;
    }

    /** Signed, expiring download URL. $inline only takes effect for images (not SVG) and PDFs. */
    public function temporaryUrl(Attachment $attachment, bool $inline = false, ?int $ttl = null): string
    {
        return URL::temporarySignedRoute(
            'attachments.download',
            now()->addSeconds($ttl ?? $this->ttl()),
            ['attachment' => $attachment->getKey()] + ($inline ? ['inline' => 1] : []),
        );
    }

    /**
     * The download response. Callers must have authorized the request (tenant + Gate); the route does.
     * Inline responses always stream through PHP (an S3 redirect cannot carry nosniff or the CSP sandbox).
     *
     * @throws AttachmentNotAvailable
     */
    public function response(Attachment $attachment, bool $inline = false): Response
    {
        if (! $attachment->isDownloadable()) {
            throw new AttachmentNotAvailable;
        }
        $mime = (string) $attachment->mime;
        $inline = $inline && ($mime === 'application/pdf' || (str_starts_with($mime, 'image/') && $mime !== self::SVG));
        $disposition = HeaderUtils::makeDisposition($inline ? 'inline' : 'attachment', $attachment->original_name, $this->asciiName($attachment->original_name));
        $headers = [
            'Content-Type' => $mime,
            'Content-Disposition' => $disposition,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ];
        if ($inline) {
            $headers['Content-Security-Policy'] = 'sandbox';
        }
        $storage = Storage::disk($attachment->disk);
        $mode = $this->delivery($attachment->disk);

        switch ($inline && $mode === 'redirect' ? 'stream' : $mode) {
            case 'redirect':
                $url = $storage->temporaryUrl($attachment->path, now()->addSeconds(max(1, (int) config('attachments.redirect_ttl', 60))), [
                    'ResponseContentType' => $mime,
                    'ResponseContentDisposition' => $disposition,
                ]);

                return new RedirectResponse($url, 302, ['Cache-Control' => 'no-store']);
            case 'x-accel-redirect':
                $headers['X-Accel-Redirect'] = rtrim((string) config('attachments.x_accel_prefix'), '/').'/'.$attachment->path;

                return new Response('', 200, $headers);
            case 'x-sendfile':
                $headers['X-Sendfile'] = $storage->path($attachment->path);

                return new Response('', 200, $headers);
            default:
                // own loop instead of fpassthru (which may mmap and write the whole file at once): first bytes go out at once
                return new StreamedResponse(function () use ($storage, $attachment) {
                    $stream = $storage->readStream($attachment->path);
                    if (! is_resource($stream)) {
                        return;
                    }
                    while (! feof($stream) && ($chunk = fread($stream, 65536)) !== false) {
                        echo $chunk;
                        flush();
                    }
                    fclose($stream);
                }, 200, $headers + ['Content-Length' => (string) $attachment->size]);
        }
    }

    /** Scan a stored file and record the verdict (run by the ScanAttachment job). */
    public function scan(Attachment $attachment): void
    {
        $stream = Storage::disk($attachment->disk)->readStream($attachment->path);
        if (! is_resource($stream)) {
            throw new \RuntimeException("Attachment {$attachment->getKey()} has no file to scan.");
        }
        try {
            $signature = $this->scanner()->scan($stream);
        } finally {
            fclose($stream);
        }

        $attachment->forceFill(['status' => $signature === null ? Attachment::STATUS_CLEAN : Attachment::STATUS_INFECTED])->save();
        Event::dispatch($signature === null ? new AttachmentScanned($attachment) : new AttachmentInfected($attachment, $signature));
    }

    public function detach(Attachment $attachment): void
    {
        $attachment->delete();
        Event::dispatch(new AttachmentDeleted($attachment, false));
    }

    /**
     * Delete the row and the file (the file stays while a deduplicated row still points at it), plus any staged
     * presigned upload. The row is deleted under a lock first, so a concurrent dedupe either sees it (and its row
     * keeps the file) or writes its own file.
     */
    public function purge(Attachment $attachment): void
    {
        DB::connection($attachment->getConnectionName())->transaction(function () use ($attachment) {
            Attachment::withTrashed()->whereKey($attachment->getKey())->lockForUpdate()->first();
            Attachment::withTrashed()->whereKey($attachment->getKey())->forceDelete();
        });
        $storage = Storage::disk($attachment->disk);
        if (is_string($staging = $attachment->meta['staging'] ?? null)) {
            $storage->delete($staging);
        }
        $shared = $attachment->sha256 !== null && Attachment::withTrashed()
            ->where('sha256', $attachment->sha256)
            ->where('disk', $attachment->disk)
            ->where('path', $attachment->path)
            ->exists();
        if (! $shared) {
            $storage->delete($attachment->path);
        }
        $attachment->exists = false;
        Event::dispatch(new AttachmentDeleted($attachment, true));
    }

    public function scanning(): bool
    {
        return ! $this->scanner() instanceof NullScanner;
    }

    public function scanner(): Scanner
    {
        return $this->app->make(Scanner::class);
    }

    /** Refuse a disk that could expose files publicly; returns the disk name. */
    public function assertPrivateDisk(): string
    {
        $disk = (string) config('attachments.disk');
        if (self::publicDiskProblem($disk) !== null) {
            throw new LogicException((string) self::publicDiskProblem($disk));
        }

        return $disk;
    }

    public static function publicDiskProblem(string $disk): ?string
    {
        $config = config("filesystems.disks.{$disk}");

        return match (true) {
            $disk === 'public' => "attachments.disk must not be the 'public' disk.",
            ! is_array($config) => "attachments.disk '{$disk}' is not configured in config/filesystems.php.",
            ($config['visibility'] ?? null) === 'public' => "attachments.disk '{$disk}' has public visibility; use a private disk.",
            default => null,
        };
    }

    /**
     * Rules of a collection (defaults for undeclared collections).
     *
     * @return array{mimes: list<string>, max_size: int, max_files: int|null, max_pixels: int|null, allow_svg: bool}
     */
    public function rules(string $collection): array
    {
        if (preg_match('/^[A-Za-z0-9._-]{1,64}$/', $collection) !== 1) {
            throw new AttachmentRejected('Invalid collection name.');
        }
        $rules = (array) (((array) config('attachments.collections', []))[$collection] ?? []) + (array) config('attachments.defaults', []);

        return [
            'mimes' => array_values(array_map('strval', (array) ($rules['mimes'] ?? []))),
            'max_size' => (int) ($rules['max_size'] ?? 10485760),
            'max_files' => isset($rules['max_files']) ? (int) $rules['max_files'] : null,
            'max_pixels' => isset($rules['max_pixels']) ? (int) $rules['max_pixels'] : null,
            'allow_svg' => (bool) ($rules['allow_svg'] ?? false),
        ];
    }

    /**
     * Sniff the content type (finfo, never the extension or the client's type), apply the allow/deny lists,
     * cross-check the extension, bound image dimensions. Returns [mime, safe download name].
     *
     * @param  array{mimes: list<string>, max_size: int, max_files: int|null, max_pixels: int|null, allow_svg: bool}  $rules
     * @return array{0: string, 1: string}
     */
    protected function inspect(string $local, string $name, array $rules): array
    {
        // finfo->file() buffers several MB; the leading bytes carry the signature, so sniff only those
        $head = (string) file_get_contents($local, false, null, 0, self::SNIFF_BYTES);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($head);
        if (! is_string($mime) || $mime === '') {
            throw new AttachmentRejected('The file type could not be determined.');
        }
        $denied = in_array($mime, (array) config('attachments.denied_mimes', []), true);
        $allowed = $mime === self::SVG ? $rules['allow_svg'] : (! $denied && in_array($mime, $rules['mimes'], true));
        if (! $allowed) {
            throw new AttachmentRejected('This file type is not allowed.');
        }

        $name = $this->safeName($name);
        $extensions = MimeTypes::getDefault()->getExtensions($mime);
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($extension === '') {
            $name .= isset($extensions[0]) ? '.'.$extensions[0] : '';
        } elseif (! in_array($extension, $extensions, true)) {
            throw new AttachmentRejected('The file extension does not match its content.');
        }

        if (str_starts_with($mime, 'image/') && $mime !== self::SVG && $rules['max_pixels'] !== null) {
            $info = @getimagesize($local);
            if ($info === false || $info[0] < 1 || $info[1] < 1) {
                throw new AttachmentRejected('The image could not be read.');
            }
            if ($info[0] * $info[1] > $rules['max_pixels']) {
                throw new AttachmentRejected('The image dimensions are too large.');
            }
        }

        return [$mime, $name];
    }

    /** Base name only, no control or path characters, at most 200 characters. */
    protected function safeName(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        $name = basename($name);
        // control, quote, slash, bidi overrides/isolates and line/paragraph separators (spoof "fdp.exe" as "exe.pdf")
        $name = (string) preg_replace('/[\x00-\x1F\x7F"\/\x{0085}\x{200E}\x{200F}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', '', $name);
        $name = trim($name, " .\t");
        if (! mb_check_encoding($name, 'UTF-8')) {
            $name = '';
        }
        $name = mb_substr($name, 0, 200);

        return $name === '' ? 'file' : $name;
    }

    protected function asciiName(string $name): string
    {
        $ascii = (string) preg_replace('/[^\x20-\x7E]|[%\/\\\\]/', '', Str::ascii($name));

        return $ascii !== '' ? $ascii : 'file';
    }

    /**
     * A local file to inspect: [path, is temporary copy, client name].
     *
     * @param  UploadedFile|string|resource|mixed  $file
     * @return array{0: string, 1: bool, 2: string}
     */
    protected function localCopy($file, int $maxSize): array
    {
        if ($file instanceof UploadedFile) {
            if (! $file->isValid() || ($path = $file->getRealPath()) === false) {
                throw new AttachmentRejected('The upload failed.');
            }

            return [$path, false, $file->getClientOriginalName()];
        }
        if (is_string($file)) {
            if (! is_file($file) || ! is_readable($file)) {
                throw new AttachmentRejected('The file does not exist.');
            }

            return [$file, false, basename($file)];
        }
        if (is_resource($file)) {
            [$path] = $this->spool($file, $maxSize);

            return [$path, true, 'file'];
        }

        throw new AttachmentRejected('Unsupported file input.');
    }

    /**
     * Copy a stream to a temp file in chunks, stopping once it exceeds $maxSize.
     *
     * @param  resource  $stream
     * @return array{0: string}
     */
    protected function spool($stream, int $maxSize): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'att');
        $out = fopen($path, 'wb');
        if ($out === false) {
            throw new \RuntimeException('Could not create a temporary file.');
        }
        $total = 0;
        try {
            while (! feof($stream)) {
                $chunk = fread($stream, self::CHUNK);
                if ($chunk === false) {
                    break;
                }
                $total += strlen($chunk);
                if ($total > $maxSize) {
                    throw new AttachmentRejected('The file is too large.');
                }
                fwrite($out, $chunk);
            }
        } catch (\Throwable $e) {
            fclose($out);
            @unlink($path);
            throw $e;
        }
        fclose($out);

        return [$path];
    }

    protected function checkSize(int $size, int $maxSize): void
    {
        if ($size < 1) {
            throw new AttachmentRejected('The file is empty.');
        }
        if ($size > $maxSize) {
            throw new AttachmentRejected('The file is too large.');
        }
    }

    /** Pre-check (cheap); createCounted() re-counts under a lock. Unfinished presigned uploads do not count. */
    protected function checkCount(Model $model, string $collection, ?int $maxFiles): void
    {
        if ($maxFiles !== null && $this->countFiles($model, $collection) >= $maxFiles) {
            throw new AttachmentRejected("This collection holds at most {$maxFiles} files.");
        }
    }

    protected function countFiles(Model $model, string $collection): int
    {
        return Attachment::query()
            ->where('attachable_type', $model->getMorphClass())
            ->where('attachable_id', (string) $model->getKey())
            ->where('collection', $collection)
            ->whereNotNull('sha256')
            ->count();
    }

    /**
     * Insert the row; with max_files, count and insert while holding a lock on the parent row, so concurrent
     * uploads to one model cannot both pass the limit.
     *
     * @param  array<string, mixed>  $row
     */
    protected function createCounted(array $row, Model $model, ?int $maxFiles, ?\Closure $before = null): ?Attachment
    {
        return DB::connection((new Attachment)->getConnectionName())->transaction(function () use ($row, $model, $maxFiles, $before) {
            if ($maxFiles !== null) {
                $this->lockParent($model);
                $this->checkCount($model, (string) $row['collection'], $maxFiles);
            }
            if ($before !== null && ($row = $before($row)) === null) {
                return null;
            }

            return Attachment::query()->create($row);
        });
    }

    /**
     * Reuse the file of an existing live row with the same content in the same tenant. The row is locked while
     * the new row is inserted, so purge() (which deletes under the same lock) cannot remove the file in between.
     *
     * @param  array<string, mixed>  $row
     */
    protected function createDeduplicated(array $row, Model $model, ?int $maxFiles): ?Attachment
    {
        return $this->createCounted($row, $model, $maxFiles, function (array $row) {
            $existing = Attachment::query()
                ->where('sha256', $row['sha256'])
                ->where('disk', $row['disk'])
                ->where('tenant_id', $row['tenant_id'])
                ->lockForUpdate()
                ->first();
            if ($existing === null || ! Storage::disk((string) $row['disk'])->exists($existing->path)) {
                return null;
            }

            return ['path' => $existing->path] + $row;
        });
    }

    /**
     * Lock the parent row inside the current attachments transaction. shortcut: a parent on another connection
     * than the attachments table cannot be locked in this transaction, so max_files is then checked without it
     * (concurrent uploads may overshoot); keep both tables on one connection to get the lock.
     */
    protected function lockParent(Model $model): void
    {
        $connection = fn (?string $name) => $name ?? DB::getDefaultConnection();
        if ($connection($model->getConnectionName()) === $connection((new Attachment)->getConnectionName())) {
            $model->newQueryWithoutScopes()->whereKey($model->getKey())->lockForUpdate()->first();
        }
    }

    /** The (locked) parent of an attachment, or null when it is gone (prune handles orphans). */
    protected function lockParentOf(Attachment $attachment): ?Model
    {
        $class = Relation::getMorphedModel($attachment->attachable_type) ?? $attachment->attachable_type;
        if (! is_subclass_of($class, Model::class)) {
            return null;
        }
        $parent = (new $class)->newQueryWithoutScopes()->whereKey($attachment->attachable_id)->first();
        if (! $parent instanceof Model) {
            return null;
        }
        $this->lockParent($parent);

        return $parent;
    }

    /**
     * shortcut: counted without a lock, so simultaneous presigns of one user can exceed the cap by the number
     * of concurrent requests; it bounds abuse, it is not an exact quota.
     */
    protected function checkPendingPresigns(?string $uploadedBy): void
    {
        $max = config('attachments.max_pending_presigns', 20);
        if ($max === null || $uploadedBy === null) {
            return;
        }
        $pending = Attachment::query()->whereNull('sha256')->where('uploaded_by', $uploadedBy)->count();
        if ($pending >= (int) $max) {
            throw new AttachmentRejected('Too many unfinished uploads; complete or wait for them to expire.');
        }
    }

    protected function write(string $disk, string $path, string $local): void
    {
        $in = fopen($local, 'rb');
        if ($in === false) {
            throw new \RuntimeException('Could not read the file.');
        }
        try {
            if (! Storage::disk($disk)->writeStream($path, $in)) {
                throw new \RuntimeException('Could not write the attachment.');
            }
        } finally {
            if (is_resource($in)) {
                fclose($in);
            }
        }
    }

    /** {tenant or _}/{yyyy}/{mm}/{ulid}: no client-supplied text in the path. */
    public function path(?string $tenant, string $id): string
    {
        return $this->tenantSegment($tenant).'/'.now()->format('Y/m').'/'.$id;
    }

    protected function tenantSegment(?string $tenant): string
    {
        return match (true) {
            $tenant === null || $tenant === '' => '_',
            // never starting with "_": "_" is the no-tenant segment and "_incoming" the staging prefix
            preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $tenant) === 1 => $tenant,
            default => 'h-'.substr(hash('sha256', $tenant), 0, 32),
        };
    }

    /** The model's tenant (config attachments.tenant_attribute), or null when it has none. */
    public function tenantOfModel(Model $model): ?string
    {
        $attribute = config('attachments.tenant_attribute', 'tenant_id');
        if (! is_string($attribute) || $attribute === '') {
            return null;
        }
        // a model loaded with select() lacks the column: read it, so the wrong tenant is never stored
        if ($model->exists && ! array_key_exists($attribute, $model->getAttributes()) && $this->hasColumn($model, $attribute)) {
            $value = $model->newQueryWithoutScopes()->whereKey($model->getKey())->value($attribute);
        } else {
            $value = $model->getAttribute($attribute);
        }

        return $value === null || $value === '' ? null : (string) $value;
    }

    /** @var array<string, bool> */
    private array $columns = [];

    private function hasColumn(Model $model, string $column): bool
    {
        $key = $model->getConnectionName().'|'.$model->getTable().'|'.$column;

        return $this->columns[$key] ??= $model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), $column);
    }

    /**
     * Tenant for a new attachment: explicit, else TenantResolver::current(), else the model's tenant attribute.
     * A model that belongs to another tenant than the resolved one is refused.
     */
    protected function tenantFor(Model $model, ?string $tenant): ?string
    {
        $tenant ??= $this->tenant();
        $own = $this->tenantOfModel($model);
        if ($own === null) {
            return $tenant;
        }
        if ($tenant !== null && $tenant !== $own) {
            throw new TenantMismatch('The model belongs to another tenant.');
        }

        return $own;
    }

    protected function stored(Attachment $attachment): void
    {
        Event::dispatch(new AttachmentStored($attachment));
        if ($attachment->status !== Attachment::STATUS_PENDING) {
            return;
        }
        try {
            Bus::dispatch((new ScanAttachment($attachment->getKey()))
                ->onConnection(config('attachments.queue.connection'))
                ->onQueue(config('attachments.queue.name'))
                ->afterCommit());
        } catch (\Throwable $e) {
            // sync queue: the file is stored and stays pending (never served); attachments:rescan retries
            Log::warning('attachments: scan of '.$attachment->getKey().' failed, file stays pending: '.$e->getMessage());
        }
    }

    protected function delivery(string $disk): string
    {
        $mode = (string) config('attachments.delivery', 'auto');
        if ($mode !== 'auto') {
            return $mode;
        }

        return config("filesystems.disks.{$disk}.driver") === 's3' ? 'redirect' : 'stream';
    }

    protected function ttl(): int
    {
        return max(1, (int) config('attachments.url_ttl', 300));
    }

    protected function tenant(): ?string
    {
        return $this->app->make(TenantResolver::class)->current($this->app->bound('request') ? $this->app->make('request') : null);
    }

    protected function userId(): ?string
    {
        $user = $this->app->bound('request') ? $this->app->make('request')->user() : null;
        $id = $user instanceof \Illuminate\Contracts\Auth\Authenticatable ? $user->getAuthIdentifier() : null;

        return $id === null ? null : (string) $id;
    }
}
