<?php

namespace ElgiborSolution\Attachments\Tests\Fixtures;

use ElgiborSolution\Attachments\Concerns\HasAttachments;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Post extends Model
{
    use HasAttachments;
    use SoftDeletes;

    public $timestamps = false;

    protected $guarded = [];
}
