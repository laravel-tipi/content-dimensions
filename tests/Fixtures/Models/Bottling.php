<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

class Bottling extends Model
{
    protected $table = 'bottlings';

    protected $guarded = [];

    public $timestamps = false;
}
