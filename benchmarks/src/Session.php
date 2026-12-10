<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks;

use Illuminate\Auth\SessionGuard;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Encryption\Encrypter;

/**
 * The signed-in editor every request comes from: a database session
 * (seeded) and its encrypted cookie, as a browser would send it.
 */
final class Session
{
    public const int USER_ID = 1;

    public const string ID = 'benchmarksessionbenchmarksessionbenchmar';

    public const string TOKEN = 'benchmarkcsrftokenbenchmarkcsrftokenbenc';

    public const string COOKIE = 'bench_session';

    /**
     * The sessions table row.
     *
     * @return array<string, mixed>
     */
    public static function row(): array
    {
        $attributes = [
            '_token' => self::TOKEN,
            '_previous' => ['url' => 'http://localhost/wines'],
            '_flash' => ['old' => [], 'new' => []],
            'login_web_'.sha1(SessionGuard::class) => self::USER_ID,
        ];

        return [
            'id' => self::ID,
            'user_id' => self::USER_ID,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'benchmark',
            'payload' => base64_encode(serialize($attributes)),
            'last_activity' => time(),
        ];
    }

    /**
     * The session cookie's value, encrypted as EncryptCookies expects.
     */
    public static function cookie(string $appKey): string
    {
        $key = base64_decode(substr($appKey, 7), true);
        $encrypter = new Encrypter($key, 'aes-256-cbc');

        return $encrypter->encrypt(CookieValuePrefix::create(self::COOKIE, $encrypter->getKey()).self::ID, false);
    }
}
