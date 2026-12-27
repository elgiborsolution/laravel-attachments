<?php

return [
    /*
     * Private disk for stored files. Refused at boot when it is the `public` disk or its visibility is public.
     */
    'disk' => env('ATTACHMENTS_DISK', 'local'),

    /*
     * Load the package migration (table `attachments`). Set false after publishing it (tag attachments-migrations).
     */
    'migrations' => true,

    'routes' => [
        'enabled' => env('ATTACHMENTS_ROUTES_ENABLED', true),
        'prefix' => 'api/attachments',
        'middleware' => ['api', 'auth:api'],
        // The signed download route. A browser link (<a href>) carries no bearer token: use a session guard
        // here (e.g. ['web', 'auth']) for plain links, or fetch the URL with the token.
        'download_middleware' => ['api', 'auth:api'],
        // POST {prefix} (multipart upload) and the presigned-upload routes.
        'upload' => true,
        'presign' => true,
    ],

    'permissions' => [
        'create' => 'Attachments.Files.Create',
    ],

    /*
     * Models the upload API may attach to: alias => model class. Empty = the upload API accepts nothing.
     * Uploads also need the Gate `attachments.create` ($user, $model, $collection) to allow.
     */
    'attachables' => [],

    /*
     * Download URLs: signed and expiring (seconds).
     */
    'url_ttl' => (int) env('ATTACHMENTS_URL_TTL', 300),

    /*
     * auto: S3 disks redirect to a temporary URL, other disks stream through PHP.
     * stream | redirect | x-accel-redirect | x-sendfile
     */
    'delivery' => env('ATTACHMENTS_DELIVERY', 'auto'),
    // Internal nginx location mapped to the disk root (x-accel-redirect mode).
    'x_accel_prefix' => '/protected-attachments',

    /*
     * Reuse the stored file when the same content (sha256) is attached again in the same tenant.
     */
    'dedupe' => false,

    /*
     * null = no scanning (files are clean at once). 'clamav' = scan with clamd on a queue; downloads wait for `clean`.
     * Or a class implementing ElgiborSolution\Attachments\Scanning\Scanner.
     */
    'scanner' => env('ATTACHMENTS_SCANNER'),
    'clamav' => [
        // unix:///var/run/clamav/clamd.ctl or tcp://127.0.0.1:3310
        'socket' => env('ATTACHMENTS_CLAMAV_SOCKET', 'unix:///var/run/clamav/clamd.ctl'),
        'timeout' => 30,
        'chunk_size' => 8192,
    ],
    'queue' => [
        'connection' => env('ATTACHMENTS_QUEUE_CONNECTION'),
        'name' => env('ATTACHMENTS_QUEUE'),
    ],

    /*
     * Content types that are never accepted, whatever a collection allows. SVG is allowed only with a
     * collection's `allow_svg`, and is then always served as a download.
     */
    'denied_mimes' => [
        'image/svg+xml',
        'text/html',
        'application/xhtml+xml',
        'text/xml',
        'application/xml',
        'text/javascript',
        'application/javascript',
        'text/x-php',
        'application/x-httpd-php',
        'text/x-shellscript',
        'application/x-dosexec',
        'application/vnd.microsoft.portable-executable',
        'application/x-msdos-program',
        'application/x-msdownload',
        'application/x-executable',
        'application/x-elf',
        'application/x-sharedlib',
        'application/x-pie-executable',
        'application/x-mach-binary',
        'application/java-archive',
    ],

    /*
     * Rules for collections not listed below.
     */
    'defaults' => [
        'mimes' => ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'],
        'max_size' => 10 * 1024 * 1024,   // bytes
        'max_files' => null,              // per model and collection
        'max_pixels' => 40_000_000,       // images: width * height
        'allow_svg' => false,
    ],

    /*
     * Per-collection rules; missing keys fall back to `defaults`.
     * 'invoices' => ['mimes' => ['application/pdf'], 'max_size' => 5 * 1024 * 1024, 'max_files' => 10],
     */
    'collections' => [],
];
