<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Measure;

/**
 * Summaries of a request's runs, per metric:
 *
 * - full: the whole request, booting included (what PHP-FPM runs);
 * - boot: autoloader, application, configuration, providers;
 * - handle: the request without booting (middleware, routing, controller,
 *   response, terminating);
 * - app: handle minus data: middleware (session, authentication,
 *   permissions, settings, context), routing, validation, response;
 * - data: database and Eloquent in the controller;
 * - db: the data's queries (running and fetching);
 * - eloquent: data minus db (building queries, hydrating, relations,
 *   reading attributes, serializing; with the package, its work);
 * - db_other: the other queries of the request (session, user,
 *   permissions, cache).
 *
 * Times in milliseconds; memory in bytes, the peak above the phase's start
 * (full: above the process's memory before the request).
 */
final class Stats
{
    public const array TIMES = ['full', 'boot', 'handle', 'app', 'data', 'db', 'eloquent', 'db_other'];

    public const array MEMORY = ['full', 'boot', 'handle', 'data'];

    /**
     * @param  list<array<string, mixed>>  $runs
     * @return array<string, mixed>
     */
    public static function summarize(array $runs): array
    {
        $metrics = [];

        foreach ($runs as $run) {
            $phases = $run['phases'];
            $database = $run['database'];
            $data = $phases['data']['time'] ?? 0.0;

            $times = [
                'full' => $phases['request']['time'],
                'boot' => $phases['boot']['time'],
                'handle' => $phases['handle']['time'],
                'app' => $phases['handle']['time'] - $data,
                'data' => $data,
                'db' => $database['dataTime'],
                'eloquent' => $data - $database['dataTime'],
                'db_other' => $database['time'] - $database['dataTime'],
            ];

            foreach ($times as $metric => $value) {
                $metrics['time'][$metric][] = $value;
            }

            foreach (['full' => 'request', 'boot' => 'boot', 'handle' => 'handle', 'data' => 'data'] as $metric => $phase) {
                $metrics['memory'][$metric][] = $phases[$phase]['memory'] ?? 0;
            }

            $metrics['queries']['total'][] = $database['queries'];
            $metrics['queries']['data'][] = $database['dataQueries'];
            $metrics['bytes'][] = $run['bytes'];
        }

        $summary = ['runs' => count($runs)];

        foreach ($metrics['time'] as $metric => $values) {
            $summary['time'][$metric] = self::distribution($values);
        }

        foreach ($metrics['memory'] as $metric => $values) {
            $summary['memory'][$metric] = (int) self::percentile($values, 50);
        }

        $summary['queries'] = ['total' => (int) self::percentile($metrics['queries']['total'], 50), 'data' => (int) self::percentile($metrics['queries']['data'], 50)];
        $summary['bytes'] = (int) self::percentile($metrics['bytes'], 50);

        return $summary;
    }

    /**
     * @param  list<float>  $values
     * @return array{median: float, p95: float, p99: float, min: float, max: float}
     */
    private static function distribution(array $values): array
    {
        return [
            'median' => round(self::percentile($values, 50), 3),
            'p95' => round(self::percentile($values, 95), 3),
            'p99' => round(self::percentile($values, 99), 3),
            'min' => round(min($values), 3),
            'max' => round(max($values), 3),
        ];
    }

    /**
     * Linear interpolation between the closest ranks.
     *
     * @param  list<int|float>  $values
     */
    private static function percentile(array $values, float $percentile): float
    {
        sort($values);
        $rank = ($percentile / 100) * (count($values) - 1);
        $lower = (int) floor($rank);
        $upper = (int) ceil($rank);

        return $values[$lower] + ($values[$upper] - $values[$lower]) * ($rank - $lower);
    }
}
