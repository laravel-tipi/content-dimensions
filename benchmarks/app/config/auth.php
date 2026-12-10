<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Benchmarks\Models\User;

return [
    'providers' => [
        'users' => ['driver' => 'eloquent', 'model' => User::class],
    ],
];
