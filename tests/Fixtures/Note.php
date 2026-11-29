<?php

namespace SabiraKhan\EloquentMcp\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

class Note extends Model
{
    protected $connection = 'pinned';

    protected $table = 'secrets';

    protected $guarded = [];
}
