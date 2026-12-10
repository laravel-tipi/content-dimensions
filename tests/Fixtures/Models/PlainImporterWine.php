<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Tipi\ContentDimensions\Relations\DimensionalBelongsTo;

/**
 * distributor() is built as dimensional though its key is not;
 * plainImporter() is a plain belongsTo whose key is dimensional.
 */
class PlainImporterWine extends Wine
{
    public function distributor(): DimensionalBelongsTo
    {
        return $this->dimensionalBelongsTo(Importer::class);
    }

    public function plainImporter(): BelongsTo
    {
        return $this->belongsTo(Importer::class, 'importer_id');
    }
}
