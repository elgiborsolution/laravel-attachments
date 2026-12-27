<?php

namespace ElgiborSolution\Attachments;

use ElgiborSolution\Attachments\Events\AttachmentDeleted;
use ElgiborSolution\Attachments\Events\AttachmentInfected;
use ElgiborSolution\Attachments\Events\AttachmentScanned;
use ElgiborSolution\Attachments\Events\AttachmentStored;
use ElgiborSolution\Attachments\Exceptions\AttachmentNotAvailable;
use ElgiborSolution\Attachments\Exceptions\AttachmentRejected;
use ElgiborSolution\Attachments\Jobs\ScanAttachment;
use ElgiborSolution\Attachments\Models\Attachment;
use ElgiborSolution\Attachments\Scanning\NullScanner;
use ElgiborSolution\Attachments\Scanning\Scanner;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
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
     *
     * @throws AttachmentRejected
     */
    public function store(Model $model, $file, string $collection = 'default', ?string $name = null, ?string $uploadedBy = null): Attachment
    {
        $disk = $this->assertPrivateDisk();
        $rules = $this->rules($collection);
        [$local, $temporary, $clientName] = $this->localCopy($file, $rules['max_size']);

        try {
            $size = (int) filesize($local);
            $this->checkSize($size, $rules['max_size']);
            [$mime, $name] = $this->inspect($local, $name ?? $clientName, $rules);
            $this->checkCount($model, $collection, $rules['max_files']);

            $tenant = $this->tenant();
            $sha256 = (string) hash_file('sha256', $local);
            $id = (string) Str::ulid();
            $existing = config('attachments.dedupe') ? $this->duplicateOf($tenant, $sha256, $disk) : null;
            $path = $existing->path ?? $this->path($tenant, $id);

            if ($existing === null) {
                $this->write($disk, $path, $local);
            }

            try {
                $attachment = Attachment::query()->create([
                    'id' => $id,
                    'tenant_id' => $tenant,
                    'attachable_type' => $model->getMorphClass(),
                    'attachable_id' => (string) $model->getKey(),
                    'collection' => $collection,
                    'disk' => $disk,
                    'path' => $path,
                    'original_name' => $name,
                    'mime' => $mime,
                    'size' => $size,
                    'sha256' => $sha256,
                    'uploaded_by' => $uploadedBy ?? $this->userId(),
                    'status' => $this->scanning() ? Attachment::STATUS_PENDING : Attachment::STATUS_CLEAN,
                ]);
            } catch (\Throwable $e) {
                if ($existing === null) {
                    Storage::disk($disk)->delete($path);
                }
                throw $e;
            }
        } finally {
            if ($temporary) {
                @unlink($local);
            }
        }

        $this->stored($attachment);

        return $attachment;
    }

    /**
     * Start a presigned (direct-to-S3) upload: a pending row awaiting the object, and the PUT URL.
     *
     * @return array{attachment: Attachment, url: string, headers: array<string, mixed>, expires_at: string}
     */
    public function presign(Model $model, string $collection, string $name, int $size, ?string $uploadedBy = null): array
    {
        $disk = $this->assertPrivateDisk();
        $adapter = Storage::disk($disk);
        if (! $adapter->providesTemporaryUploadUrls()) {
            throw new AttachmentRejected('Presigned uploads are not supported by the attachments disk.');
        }
        $rules = $this->rules($collection);
        $this->checkSize($size, $rules['max_size']);
        $name = $this->safeName($name);
        $this->checkCount($model, $collection, $rules['max_files']);

        $tenant = $this->tenant();
        $id = (string) Str::ulid();
        $path = $this->path($tenant, $id);
        $expires = now()->addSeconds($this->ttl());
        $upload = $adapter->temporaryUploadUrl($path, $expires);

        $attachment = Attachment::query()->create([
            'id' => $id,
            'tenant_id' => $tenant,
            'attachable_type' => $model->getMorphClass(),
            'attachable_id' => (string) $model->getKey(),
            'collection' => $collection,
            'disk' => $disk,
            'path' => $path,
            'original_name' => $name,
            'uploaded_by' => $uploadedBy ?? $this->userId(),
            'status' => Attachment::STATUS_PENDING,
            'meta' => ['awaiting_upload' => true, 'expected_size' => $size],
        ]);

        return ['attachment' => $attachment, 'url' => $upload['url'], 'headers' => $upload['headers'], 'expires_at' => $expires->toIso8601String()];
    }

    /**
     * Finish a presigned upload: check size, sniff the content type and hash the object by streaming it.
     * A rejected object is deleted with its row.
     *
     * @throws AttachmentRejected
     */
    public function complete(Attachment $attachment): Attachment
    {
        if (! $attachment->awaitingUpload()) {
            throw new AttachmentRejected('The upload is already completed.');
        }
        $storage = Storage::disk($attachment->disk);
        $rules = $this->rules($attachment->collection);
        $local = null;

        try {
            if (! $storage->exists($attachment->path)) {
                throw new AttachmentRejected('The uploaded file was not found.');
            }
            $size = $storage->size($attachment->path);
            $this->checkSize($size, $rules['max_size']);
            if ($size !== (int) ($attachment->meta['expected_size'] ?? -1)) {
                throw new AttachmentRejected('The uploaded file size does not match the declared size.');
            }
            $stream = $storage->readStream($attachment->path);
            if (! is_resource($stream)) {
                throw new AttachmentRejected('The uploaded file was not found.');
            }
            [$local] = $this->spool($stream, $rules['max_size']);
            [$mime, $name] = $this->inspect($local, $attachment->original_name, $rules);

            $attachment->forceFill([
                'mime' => $mime,
                'size' => $size,
                'original_name' => $name,
                'sha256' => hash_file('sha256', $local),
                'status' => $this->scanning() ? Attachment::STATUS_PENDING : Attachment::STATUS_CLEAN,
                'meta' => null,
            ])->save();
        } catch (AttachmentRejected $e) {
            $storage->delete($attachment->path);
            $attachment->forceDelete();
            throw $e;
        } finally {
            if ($local !== null) {
                @unlink($local);
            }
        }

        $this->stored($attachment);

        return $attachment;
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

        switch ($this->delivery($attachment->disk)) {
            case 'redirect':
                $url = $storage->temporaryUrl($attachment->path, now()->addSeconds($this->ttl()), [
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

    /** Delete the row and the file (the file stays while a deduplicated row still points at it). */
    public function purge(Attachment $attachment): void
    {
        $shared = $attachment->sha256 !== null && Attachment::withTrashed()
            ->where('sha256', $attachment->sha256)
            ->where('disk', $attachment->disk)
            ->where('path', $attachment->path)
            ->whereKeyNot($attachment->getKey())
            ->exists();
        if (! $shared) {
            Storage::disk($attachment->disk)->delete($attachment->path);
        }
        $attachment->forceDelete();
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
        $name = (string) preg_replace('/[\x00-\x1F\x7F"\/]+/u', '', $name) ?: '';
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

    protected function checkCount(Model $model, string $collection, ?int $maxFiles): void
    {
        if ($maxFiles === null) {
            return;
        }
        $count = Attachment::query()
            ->where('attachable_type', $model->getMorphClass())
            ->where('attachable_id', (string) $model->getKey())
            ->where('collection', $collection)
            ->count();
        if ($count >= $maxFiles) {
            throw new AttachmentRejected("This collection holds at most {$maxFiles} files.");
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

    protected function duplicateOf(?string $tenant, string $sha256, string $disk): ?Attachment
    {
        return Attachment::withTrashed()
            ->where('sha256', $sha256)
            ->where('disk', $disk)
            ->where('tenant_id', $tenant)
            ->first();
    }

    /** {tenant or _}/{yyyy}/{mm}/{ulid}: no client-supplied text in the path. */
    public function path(?string $tenant, string $id): string
    {
        $segment = match (true) {
            $tenant === null || $tenant === '' => '_',
            preg_match('/^[A-Za-z0-9_-]{1,64}$/', $tenant) === 1 => $tenant,
            default => 'h-'.substr(hash('sha256', $tenant), 0, 32),
        };

        return $segment.'/'.now()->format('Y/m').'/'.$id;
    }

    protected function stored(Attachment $attachment): void
    {
        Event::dispatch(new AttachmentStored($attachment));
        if ($attachment->status === Attachment::STATUS_PENDING) {
            Bus::dispatch((new ScanAttachment($attachment->getKey()))
                ->onConnection(config('attachments.queue.connection'))
                ->onQueue(config('attachments.queue.name'))
                ->afterCommit());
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
