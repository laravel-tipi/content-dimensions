<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

class Importer extends Model
{
    protected $table = 'importers';

    protected $guarded = [];

    public $timestamps = false;
}
