<?php

namespace ElgiborSolution\Attachments\Http\Controllers;

use Dedoc\Scramble\Attributes\QueryParameter;
use ElgiborSolution\Attachments\AttachmentManager;
use ElgiborSolution\Attachments\Models\Attachment;
use ElgiborSolution\Support\Http\ApiResponse;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every action re-checks the tenant (TenantResolver) and the app's Gates; a signed URL alone grants nothing.
 * Gates `attachments.view` ($user, Attachment) and `attachments.create` ($user, Model, collection) deny until
 * the app defines them.
 */
class AttachmentController extends Controller
{
    public function __construct(private AttachmentManager $attachments, private TenantResolver $tenants) {}

    /**
     * Upload a file (multipart) and attach it to a model.
     *
     * The model type must be listed in `attachments.attachables`, and the Gate `attachments.create` must allow it.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->targetRules() + [
            'file' => ['required', 'file'],
            'name' => ['nullable', 'string', 'max:255'],
        ]);
        [$model, $collection] = $this->target($request, $data);
        $file = $request->file('file');
        if (! $file instanceof \Illuminate\Http\UploadedFile) {
            throw new \ElgiborSolution\Attachments\Exceptions\AttachmentRejected('The upload failed.');
        }

        $attachment = $this->attachments->store($model, $file, $collection, $data['name'] ?? null, $this->userId($request));

        return $this->json($this->present($attachment), 201);
    }

    /**
     * Start a presigned upload, then call complete.
     *
     * S3 disks answer `method: POST` (multipart form: send every `fields` entry, then the `file` part; the policy
     * fixes the byte size). Other disks answer `method: PUT` with `headers`. The target is a staging key.
     */
    public function presign(Request $request): JsonResponse
    {
        $data = $request->validate($this->targetRules() + [
            'name' => ['required', 'string', 'max:255'],
            'size' => ['required', 'integer', 'min:1'],
        ]);
        [$model, $collection] = $this->target($request, $data);

        $result = $this->attachments->presign($model, $collection, $data['name'], (int) $data['size'], $this->userId($request));

        return $this->json([
            'id' => $result['attachment']->getKey(),
            'upload' => ['method' => $result['method'], 'url' => $result['url'], 'headers' => $result['headers'], 'fields' => $result['fields']],
            'expires_at' => $result['expires_at'],
        ], 201);
    }

    /**
     * Complete a presigned upload (only its uploader): verifies size, content type and hash. Idempotent.
     */
    public function complete(Request $request, string $attachment): JsonResponse
    {
        $found = $this->find($request, $attachment);
        if ($found->uploaded_by === null || $found->uploaded_by !== $this->userId($request)) {
            throw new AuthorizationException;
        }

        return $this->json($this->present($this->attachments->complete($found)));
    }

    /**
     * Attachment metadata and a signed download URL.
     */
    public function show(Request $request, string $attachment): JsonResponse
    {
        $found = $this->find($request, $attachment);
        $this->authorizeView($request, $found);

        return $this->json($this->present($found));
    }

    /**
     * Download (signed, expiring URL). Re-checks tenant and the `attachments.view` Gate.
     *
     * Use the `download_url` from the metadata endpoint as is. 403 for a bad or expired signature or a denied Gate,
     * 404 for another tenant's file, 423 while the file is not clean.
     */
    #[QueryParameter('expires', 'Expiry (Unix time), part of the signed URL.', type: 'int', required: true)]
    #[QueryParameter('signature', 'URL signature.', type: 'string', required: true)]
    #[QueryParameter('inline', 'Show images and PDFs inline (sandboxed); other types always download.', type: 'int')]
    public function download(Request $request, string $attachment): Response
    {
        $found = $this->find($request, $attachment);
        $this->authorizeView($request, $found);

        return $this->attachments->response($found, $request->boolean('inline'));
    }

    /** @return array<string, list<string>> */
    private function targetRules(): array
    {
        return [
            'attachable_type' => ['required', 'string', 'max:64'],
            'attachable_id' => ['required', 'string', 'max:64'],
            'collection' => ['nullable', 'string', 'regex:/^[A-Za-z0-9._-]{1,64}$/'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: Model, 1: string}
     */
    private function target(Request $request, array $data): array
    {
        $entry = ((array) config('attachments.attachables', []))[(string) $data['attachable_type']] ?? null;
        $class = is_array($entry) ? ($entry['model'] ?? null) : $entry;
        if (! is_string($class) || ! is_subclass_of($class, Model::class)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['attachable_type' => 'Unknown attachable type.']);
        }
        $collection = (string) ($data['collection'] ?? 'default');
        if (is_array($entry) && isset($entry['collections']) && ! in_array($collection, (array) $entry['collections'], true)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['collection' => 'This collection is not allowed for this type.']);
        }
        $id = (string) $data['attachable_id'];
        try {
            // a non-numeric id against an integer key is a SQL error on PostgreSQL: answer 404 instead
            $model = (new $class)->getKeyType() === 'int' && ! ctype_digit($id) ? null : $class::query()->whereKey($id)->first();
        } catch (\Illuminate\Database\QueryException) {
            $model = null; // e.g. a malformed UUID on a native uuid column
        }
        // a model of another tenant is answered like a missing one (when the model carries a tenant attribute)
        $attribute = config('attachments.tenant_attribute', 'tenant_id');
        if (! $model instanceof Model || (is_string($attribute) && $attribute !== '' && array_key_exists($attribute, $model->getAttributes())
            && $this->attachments->tenantOfModel($model) !== $this->tenants->current($request))) {
            throw new ModelNotFoundException;
        }
        if (! Gate::has('attachments.create') || Gate::forUser($request->user())->denies('attachments.create', [$model, $collection])) {
            throw new AuthorizationException;
        }

        return [$model, $collection];
    }

    /** Not found, soft-deleted or another tenant's: all 404 (existence is not revealed). */
    private function find(Request $request, string $id): Attachment
    {
        $attachment = Attachment::query()->find($id);
        if (! $attachment instanceof Attachment || $attachment->tenant_id !== $this->tenants->current($request)) {
            throw new ModelNotFoundException;
        }

        return $attachment;
    }

    private function authorizeView(Request $request, Attachment $attachment): void
    {
        if (! Gate::has('attachments.view') || Gate::forUser($request->user())->denies('attachments.view', $attachment)) {
            throw new AuthorizationException;
        }
    }

    /** @return array<string, mixed> */
    private function present(Attachment $attachment): array
    {
        return [
            'id' => $attachment->id,
            'collection' => $attachment->collection,
            'original_name' => $attachment->original_name,
            'mime' => $attachment->mime,
            'size' => $attachment->size,
            'sha256' => $attachment->sha256,
            'status' => $attachment->status,
            'uploaded_by' => $attachment->uploaded_by,
            'created_at' => $attachment->created_at?->toIso8601String(),
            'download_url' => $attachment->isDownloadable() ? $this->attachments->temporaryUrl($attachment) : null,
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function json(array $data, int $status = 200): JsonResponse
    {
        if (ApiResponse::enabled()) {
            return $status === 201 ? ApiResponse::created($data) : ApiResponse::success($data);
        }

        return new JsonResponse($data, $status);
    }

    private function userId(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return $id === null ? null : (string) $id;
    }
}
