<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Measure;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use RuntimeException;
use Tipi\ContentDimensions\Benchmarks\Session;

/**
 * Sends each request to the application in a new process forked from this
 * one, as PHP-FPM serves a request: compiled code is shared (OPcache),
 * nothing else. This process never loads Laravel; it only forks, sets up
 * the request (what the web server does), and collects the probe's
 * results.
 */
final class Runner
{
    public function __construct(
        private readonly string $root,
        private readonly string $cookie,
    ) {}

    /**
     * Measure one request kind in one context: one warm-up request, then
     * up to $definition['runs'] runs within its time budget (at least 3).
     *
     * @param  array<string, mixed>  $definition
     * @param  array<string, string>  $context
     * @return array{runs: list<array<string, mixed>>, hash: ?string, status: int}
     */
    public function measure(array $definition, array $context): array
    {
        $runs = [];
        $started = microtime(true);
        $hash = null;

        for ($run = -1; $run < $definition['runs']; $run++) {
            if ($run >= 3 && microtime(true) - $started > $definition['budget']) {
                break;
            }

            $index = max(0, $run) + ($run < 0 ? 10_000 : 0);
            $path = $definition['path'] instanceof \Closure ? ($definition['path'])($index) : $definition['path'];
            $query = [...$context, ...($definition['query'])($index)];
            $payload = $definition['payload'] !== null ? ($definition['payload'])($index) : null;

            $result = $this->request($definition['method'], $path, $query, $payload);

            if ($result['status'] >= 400) {
                throw new RuntimeException("{$definition['method']} {$path}?".http_build_query($query)." answered {$result['status']}: ".substr((string) $result['body'], 0, 2000));
            }

            if ($run === 0) {
                $hash = $result['hash'];

                // BENCH_DUMP=directory keeps the bodies, to compare cases.
                if (getenv('BENCH_DUMP') && isset($result['body'])) {
                    file_put_contents(getenv('BENCH_DUMP').'/'.preg_replace('/\W+/', '-', $definition['name'].'-'.$context['market']).'.json', $result['body']);
                }
            }

            if ($run >= 0) {
                unset($result['body']);
                $runs[] = $result;
            }
        }

        return ['runs' => $runs, 'hash' => $hash];
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>
     */
    /**
     * Request processes that crashed (PHP itself, e.g. a segmentation
     * fault), retried; reported with the results.
     */
    public int $crashes = 0;

    /**
     * A request in a new process. A process that crashes is retried, twice
     * at most.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>
     */
    public function request(string $method, string $path, array $query, ?array $payload): array
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->attempt($method, $path, $query, $payload);
            } catch (ProcessCrashed $crash) {
                $this->crashes++;
                fwrite(STDERR, $crash->getMessage().($attempt < 3 ? ' Retrying.' : '')."\n");

                if ($attempt >= 3) {
                    throw $crash;
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>
     */
    private function attempt(string $method, string $path, array $query, ?array $payload): array
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = pcntl_fork();

        if ($pid === -1) {
            throw new RuntimeException('Could not fork.');
        }

        if ($pid === 0) {
            fclose($sockets[0]);

            try {
                $result = $this->serve($method, $path, $query, $payload);
            } catch (\Throwable $e) {
                $result = ['status' => 599, 'body' => (string) $e];
            }

            fwrite($sockets[1], json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
            fclose($sockets[1]);

            // Leave without running anything else (destructors, shutdown
            // functions): the request is measured.
            posix_kill(getmypid(), SIGKILL);
        }

        fclose($sockets[1]);
        stream_set_timeout($sockets[0], 86_400);
        $output = stream_get_contents($sockets[0]);
        fclose($sockets[0]);
        pcntl_waitpid($pid, $status);

        if ($output === '' || $output === false) {
            throw new ProcessCrashed("The request process of {$method} {$path} ended without a result (".(pcntl_wifsignaled($status) ? 'signal '.pcntl_wtermsig($status) : 'exit '.pcntl_wexitstatus($status)).').');
        }

        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * In the request's process: what public/index.php does, measured.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>
     */
    private function serve(string $method, string $path, array $query, ?array $payload): array
    {
        $queryString = http_build_query($query);
        $form = $method === 'GET' ? [] : ['_method' => $method, ...($payload ?? [])];

        // What the web server provides.
        $_SERVER = [
            ...$_SERVER,
            'REQUEST_METHOD' => $method === 'GET' ? 'GET' : 'POST',
            'REQUEST_URI' => $path.($queryString === '' ? '' : "?{$queryString}"),
            'QUERY_STRING' => $queryString,
            'SCRIPT_NAME' => '/index.php',
            'SCRIPT_FILENAME' => $this->root.'/benchmarks/app/public/index.php',
            'PHP_SELF' => '/index.php',
            'SERVER_NAME' => 'localhost',
            'SERVER_PORT' => '80',
            'HTTP_HOST' => 'localhost',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_USER_AGENT' => 'benchmark',
            'HTTP_COOKIE' => Session::COOKIE.'='.rawurlencode($this->cookie),
            'HTTP_X_CSRF_TOKEN' => Session::TOKEN,
            'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_TIME_FLOAT' => microtime(true),
            'REQUEST_TIME' => time(),
            ...($method === 'GET' ? [] : ['CONTENT_TYPE' => 'application/x-www-form-urlencoded']),
        ];
        unset($_SERVER['argv'], $_SERVER['argc']);
        $_GET = $query;
        $_POST = $form;
        $_COOKIE = [Session::COOKIE => $this->cookie];
        $_REQUEST = [...$_GET, ...$_POST];
        $_FILES = [];

        Probe::begin();

        require $this->root.'/vendor/autoload.php';
        $app = require $this->root.'/benchmarks/app/bootstrap/app.php';
        $kernel = $app->make(Kernel::class);
        $request = Request::capture();
        $kernel->bootstrap();

        Probe::close('boot');
        Probe::open('handle');

        $response = $kernel->handle($request);
        $body = (string) $response->getContent();

        ob_start();
        $response->send();
        ob_end_clean();

        $kernel->terminate($request, $response);

        Probe::close('handle');
        Probe::close('request');

        return [
            ...Probe::result(),
            'status' => $response->getStatusCode(),
            'bytes' => strlen($body),
            'hash' => md5(self::canonical($body)),
            'body' => $response->getStatusCode() >= 400 || getenv('BENCH_BODY') ? $body : null,
        ];
    }

    /**
     * The response with object keys sorted: storages may order attributes
     * differently, the content must be the same.
     */
    private static function canonical(string $body): string
    {
        $sort = static function (mixed $value) use (&$sort): mixed {
            if (! is_array($value)) {
                return $value;
            }

            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map($sort, $value);
        };

        return json_encode($sort(json_decode($body, true)));
    }
}

/**
 * A request process ended without a result.
 */
final class ProcessCrashed extends RuntimeException {}
