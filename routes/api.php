<?php

use ElgiborSolution\Attachments\Http\Controllers\AttachmentController;
use ElgiborSolution\Support\Http\PackageRoutes;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Support\Facades\Route;

$ulid = '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}';

PackageRoutes::api('attachments', function () use ($ulid) {
    $create = 'can:'.config('attachments.permissions.create', 'Attachments.Files.Create');

    if (config('attachments.routes.upload', true)) {
        Route::post('/', [AttachmentController::class, 'store'])->middleware($create)->name('attachments.upload');
    }
    if (config('attachments.routes.presign', true)) {
        Route::post('presign', [AttachmentController::class, 'presign'])->middleware($create)->name('attachments.presign');
        Route::post('{attachment}/complete', [AttachmentController::class, 'complete'])->middleware($create)
            ->where('attachment', $ulid)->name('attachments.complete');
    }
    Route::get('{attachment}', [AttachmentController::class, 'show'])->where('attachment', $ulid)->name('attachments.show');
});

PackageRoutes::api('attachments', function () use ($ulid) {
    Route::get('{attachment}/download', [AttachmentController::class, 'download'])
        ->middleware(ValidateSignature::class)
        ->where('attachment', $ulid)
        ->name('attachments.download');
}, ['middleware' => config('attachments.routes.download_middleware', ['api', 'auth:api'])]);
