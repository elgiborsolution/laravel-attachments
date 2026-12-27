<?php

namespace ElgiborSolution\Attachments\Concerns;

use ElgiborSolution\Attachments\Models\Attachment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * MorphMany whose keys are compared as strings: `attachable_id` is a string column so int and UUID parents
 * share one table, and PostgreSQL refuses `varchar = integer`.
 *
 * @template TDeclaringModel of Model
 *
 * @extends MorphMany<Attachment, TDeclaringModel>
 */
class AttachmentsRelation extends MorphMany
{
    public function getParentKey()
    {
        $key = parent::getParentKey();

        return $key === null ? null : (string) $key;
    }

    /**
     * @param  array<int, TDeclaringModel>  $models
     * @param  string|null  $key
     * @return array<int, mixed>
     */
    protected function getKeys(array $models, $key = null)
    {
        return array_map(fn ($value) => $value === null ? null : (string) $value, parent::getKeys($models, $key));
    }

    protected function whereInMethod(Model $model, $key)
    {
        return 'whereIn';
    }
}
