<?php

namespace ElgiborSolution\Attachments\Tests\Fixtures;

use ElgiborSolution\Attachments\Concerns\HasAttachments;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Doc extends Model
{
    use HasAttachments;
    use HasUuids;

    public $timestamps = false;

    protected $guarded = [];
}
