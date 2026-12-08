<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tipi\ContentDimensions\Tests\Fixtures\Models\UntimedWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Wine;
use Tipi\ContentDimensions\Tests\TestCase;

/*
 | Real concurrency: each writer runs in its own process with its own
 | database connection. Writers load their copy, wait until every writer
 | has loaded, then save at the same time.
 |
 | An in-memory database cannot be shared between processes: these tests
 | run on a SQLite file in WAL mode, with Laravel's default DEFERRED
 | transactions, where readers never block writers.
 */

beforeEach(function (): void {
    $this->sqliteFile = tempnam(sys_get_temp_dir(), 'tipi-dimensions-').'.sqlite';
    touch($this->sqliteFile);

    config(['database.connections.testing' => [
        ...TestCase::connection(),
        'database' => $this->sqliteFile,
        'busy_timeout' => 20000,
        'journal_mode' => 'wal',
    ]]);
    DB::purge('testing');

    TestCase::createTables();

    useMarket('germany');
    useLocale('de');
});

afterEach(function (): void {
    DB::disconnect('testing');

    foreach (glob($this->sqliteFile.'*') as $file) {
        unlink($file);
    }
});

/**
 * Run each writer in its own process. A writer receives a $sync callback
 * that waits until every writer reached it. Returns the error each
 * writer threw, or null.
 *
 * @param  list<Closure(Closure): void>  $writers
 * @return list<string|null>
 */
function concurrently(array $writers): array
{
    $directory = sys_get_temp_dir().'/tipi-dimensions-concurrency-'.bin2hex(random_bytes(6));
    mkdir($directory);

    // Children must not share the parent's connection.
    DB::disconnect();

    $pids = [];

    foreach ($writers as $index => $writer) {
        $pid = pcntl_fork();

        if ($pid === -1) {
            throw new RuntimeException('Could not fork.');
        }

        if ($pid === 0) {
            $points = 0;
            $sync = function () use ($directory, $index, &$points, $writers): void {
                $point = $points++;
                touch("{$directory}/sync-{$point}-{$index}");

                $deadline = microtime(true) + 20;

                while (count(glob("{$directory}/sync-{$point}-*")) < count($writers)) {
                    if (microtime(true) > $deadline) {
                        throw new RuntimeException('Timed out waiting for the other writers.');
                    }

                    usleep(2000);
                }
            };

            try {
                $writer($sync);
                $result = '';
            } catch (Throwable $exception) {
                $result = $exception::class.': '.$exception->getMessage();
            }

            file_put_contents("{$directory}/result-{$index}", $result);
            DB::disconnect();

            // Skip PHPUnit's shutdown handlers in the child.
            posix_kill(getmypid(), SIGKILL);
        }

        $pids[] = $pid;
    }

    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }

    $results = [];

    foreach (array_keys($writers) as $index) {
        $result = @file_get_contents("{$directory}/result-{$index}");
        $results[] = $result === false ? 'The writer did not finish.' : ($result === '' ? null : $result);
    }

    array_map('unlink', glob("{$directory}/*"));
    rmdir($directory);

    return $results;
}

/**
 * A writer that loads its copy, waits for the others, then applies the
 * change and saves. $hold keeps its transaction open after writing, so
 * the other writers run into its locks.
 *
 * @param  class-string<Wine>  $class
 * @return Closure(Closure): void
 */
function writer(string $class, int|string $id, Closure $change, int $hold = 0): Closure
{
    return function (Closure $sync) use ($class, $id, $change, $hold): void {
        if ($hold > 0) {
            $class::saved(fn () => usleep($hold * 1000));
        }

        $copy = $class::query()->findOrFail($id);
        $copy->getDimensionalValues();

        $sync();

        $change($copy);
        $copy->save();
    };
}

dataset('concurrent wines', [
    'timestamps' => Wine::class,
    'no timestamps' => UntimedWine::class,
]);

it('keeps concurrent writes at different coordinates', function (string $class): void {
    $wine = wine(['locale:de' => ['name' => 'Saperawi']], class: $class);

    $errors = concurrently([
        writer($class, $wine->getKey(), fn (Wine $copy) => $copy->at(market: 'germany')->volume = 750, hold: 300),
        writer($class, $wine->getKey(), fn (Wine $copy) => $copy->at(market: 'eu', locale: 'en')->bottle_name = 'Saperavi EU', hold: 300),
    ]);

    expect($errors)->toBe([null, null])
        ->and(reload($wine)->getDimensionalValues())->toBe([
            'locale:de' => ['name' => 'Saperawi'],
            'locale:en|market:eu' => ['bottle_name' => 'Saperavi EU'],
            'market:germany' => ['volume' => 750],
        ]);
})->with('concurrent wines');

it('keeps concurrent writes of different attributes at one coordinate', function (string $class): void {
    $wine = wine(['locale:de|market:germany' => ['bottle_name' => 'Saperawi']], class: $class);

    $errors = concurrently([
        writer($class, $wine->getKey(), fn (Wine $copy) => $copy->at(market: 'germany')->bottle_name = 'Saperawi 2020', hold: 300),
        writer($class, $wine->getKey(), fn (Wine $copy) => $copy->at(market: 'germany')->back_label = 'Trocken', hold: 300),
    ]);

    expect($errors)->toBe([null, null])
        ->and(reload($wine)->getDimensionalValues())->toBe([
            'locale:de|market:germany' => ['bottle_name' => 'Saperawi 2020', 'back_label' => 'Trocken'],
        ]);
})->with('concurrent wines');

it('inserts a missing coordinate once when two writers add it at the same time', function (string $class): void {
    $wine = wine(class: $class);

    $errors = concurrently([
        writer($class, $wine->getKey(), fn (Wine $copy) => $copy->at(market: 'germany')->bottle_name = 'Saperawi'),
        writer($class, $wine->getKey(), fn (Wine $copy) => $copy->at(market: 'germany')->back_label = 'Trocken'),
    ]);

    expect($errors)->toBe([null, null])
        ->and(rows((new $class)->dimensionalValues()->getRelated()->getTable()))->toBe([
            'locale:de|market:germany' => ['bottle_name' => 'Saperawi', 'back_label' => 'Trocken'],
        ]);
})->with('concurrent wines');

it('keeps a value written while another writer empties the coordinate', function (): void {
    $wine = wine(['locale:de|market:germany' => ['bottle_name' => 'Saperawi']]);

    $errors = concurrently([
        writer(Wine::class, $wine->getKey(), fn (Wine $copy) => $copy->at(market: 'germany')->bottle_name = null, hold: 300),
        writer(Wine::class, $wine->getKey(), fn (Wine $copy) => $copy->at(market: 'germany')->back_label = 'Trocken', hold: 300),
    ]);

    expect($errors)->toBe([null, null])
        ->and(rows())->toBe(['locale:de|market:germany' => ['back_label' => 'Trocken']]);
});

it('loses no read-modify-write of concurrent writers', function (): void {
    $wine = wine(['market:germany' => ['volume' => 0]]);

    $increment = fn (Closure $sync) => (function () use ($wine, $sync): void {
        // Loaded before the others write: the lock must read again.
        $copy = Wine::query()->findOrFail($wine->getKey());
        $copy->getDimensionalValues();

        $sync();

        $copy->lockDimensionalValuesForUpdate(function (Wine $copy): void {
            $copy->at(market: 'germany')->volume += 1;
        });
    })();

    $errors = concurrently(array_fill(0, 4, $increment));

    expect($errors)->toBe([null, null, null, null])
        ->and(reload($wine)->at(market: 'germany')->volume)->toBe(4);
});

it('leaves no rows behind when a model is deleted while a writer adds rows', function (): void {
    $wine = wine(['locale:de' => ['name' => 'Saperawi']]);

    $errors = concurrently([
        writer(Wine::class, $wine->getKey(), fn (Wine $copy) => $copy->at(market: 'germany')->volume = 750, hold: 300),
        function (Closure $sync) use ($wine): void {
            $copy = Wine::query()->findOrFail($wine->getKey());

            $sync();
            usleep(100_000);

            $copy->delete();
        },
    ]);

    expect($errors[1])->toBeNull()
        ->and(DB::table('wines')->count())->toBe(0)
        ->and(rows())->toBe([]);
});

it('refuses rows for a model deleted while the writer waited', function (): void {
    // No foreign key: only the owner lock keeps the row from being orphaned.
    $wine = wine(['locale:de' => ['name' => 'Saperawi']], class: UntimedWine::class);

    $errors = concurrently([
        function (Closure $sync) use ($wine): void {
            UntimedWine::deleted(fn () => usleep(300_000));
            $copy = UntimedWine::query()->findOrFail($wine->getKey());

            $sync();

            $copy->delete();
        },
        function (Closure $sync) use ($wine): void {
            $copy = UntimedWine::query()->findOrFail($wine->getKey());
            $copy->getDimensionalValues();

            $sync();
            usleep(100_000);

            $copy->at(market: 'germany')->volume = 750;
            $copy->save();
        },
    ]);

    expect($errors[0])->toBeNull()
        ->and($errors[1])->toStartWith('Illuminate\Database\Eloquent\ModelNotFoundException')
        ->and(rows('untimed_wine_dimensional_values'))->toBe([]);
});
