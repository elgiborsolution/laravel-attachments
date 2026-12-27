<?php

namespace ElgiborSolution\Attachments\Tests\Fixtures;

use ElgiborSolution\Attachments\Concerns\HasAttachments;
use Illuminate\Database\Eloquent\Model;

class Invoice extends Model
{
    use HasAttachments;

    public $timestamps = false;

    protected $guarded = [];
}
