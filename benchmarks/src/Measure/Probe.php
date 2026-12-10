<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Measure;

use Closure;

/**
 * Measures one request in its own process, by phase:
 *
 * - request: everything PHP-FPM would run (autoloader, bootstrap/app.php,
 *   booting, handling, sending, terminating);
 * - boot: the autoloader, creating and bootstrapping the application
 *   (configuration, providers);
 * - handle: the HTTP kernel (middleware, routing, controller, response)
 *   and terminating;
 * - data: the controller's data work (database and Eloquent: building
 *   queries, running them, hydrating, reading attributes, serializing),
 *   possibly in several parts.
 *
 * Time per phase, and memory: the peak above the memory at the phase's
 * start. Queries and their time (Laravel's: running the statement and
 * fetching the rows) are counted for the request and inside the data
 * phase.
 *
 * Needs no other class: it is loaded before the autoloader.
 */
final class Probe
{
    /**
     * @var array<string, array{start: int, memory: int, peak: int, time: float, peakDelta: int}>
     */
    private static array $phases = [];

    /**
     * @var array<string, true>
     */
    private static array $open = [];

    private static bool $inData = false;

    /**
     * @var array{queries: int, time: float, dataQueries: int, dataTime: float}
     */
    private static array $database = ['queries' => 0, 'time' => 0.0, 'dataQueries' => 0, 'dataTime' => 0.0];

    public static function begin(): void
    {
        self::$phases = [];
        self::$open = [];
        self::$database = ['queries' => 0, 'time' => 0.0, 'dataQueries' => 0, 'dataTime' => 0.0];
        memory_reset_peak_usage();

        self::open('request');
        self::open('boot');
    }

    public static function open(string $phase): void
    {
        self::mark();

        self::$phases[$phase] ??= ['start' => 0, 'memory' => 0, 'peak' => 0, 'time' => 0.0, 'peakDelta' => 0];
        self::$phases[$phase]['start'] = hrtime(true);
        self::$phases[$phase]['memory'] = memory_get_usage();
        self::$phases[$phase]['peak'] = memory_get_usage();
        self::$open[$phase] = true;
    }

    public static function close(string $phase): void
    {
        self::mark();

        $data = &self::$phases[$phase];
        $data['time'] += (hrtime(true) - $data['start']) / 1e6;
        $data['peakDelta'] = max($data['peakDelta'], $data['peak'] - $data['memory']);
        unset(self::$open[$phase]);
    }

    /**
     * Run the controller's data work as (part of) the data phase.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function data(Closure $callback): mixed
    {
        if (self::$open === []) {
            return $callback();
        }

        self::open('data');
        self::$inData = true;

        try {
            return $callback();
        } finally {
            self::$inData = false;
            self::close('data');
        }
    }

    /**
     * A query ran, taking $milliseconds.
     */
    public static function query(float $milliseconds): void
    {
        self::$database['queries']++;
        self::$database['time'] += $milliseconds;

        if (self::$inData) {
            self::$database['dataQueries']++;
            self::$database['dataTime'] += $milliseconds;
        }
    }

    /**
     * @return array{phases: array<string, array{time: float, memory: int}>, database: array{queries: int, time: float, dataQueries: int, dataTime: float}}
     */
    public static function result(): array
    {
        $phases = [];

        foreach (self::$phases as $phase => $data) {
            $phases[$phase] = ['time' => $data['time'], 'memory' => $data['peakDelta']];
        }

        return ['phases' => $phases, 'database' => self::$database];
    }

    /**
     * Attribute the peak since the last mark to every open phase, then
     * start a new window: phases nest, PHP has one peak counter.
     */
    private static function mark(): void
    {
        $peak = memory_get_peak_usage();

        foreach (self::$open as $phase => $_) {
            self::$phases[$phase]['peak'] = max(self::$phases[$phase]['peak'], $peak);
        }

        memory_reset_peak_usage();
    }
}
