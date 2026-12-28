<?php

declare(strict_types=1);

namespace EmailValidation\Yii;

use EmailValidation\Client;
use EmailValidation\Http\CurlTransport;
use EmailValidation\Http\TransportInterface;
use EmailValidation\Yii\Cache\Store;
use EmailValidation\Yii\Http\UserAgentTransport;

/**
 * Builds the checker the rule and the validator ask: from the settings ({@see Settings}), the app's cache (as a
 * {@see Store}) and a log writer. `shared()` gives one checker per set of settings and store for the whole PHP process,
 * so its memory and pause hold for every form of the request (and of a long-running worker) on the same key and
 * origin; `create()` gives a new one (your DI container then keeps it).
 */
final class Factory
{
    /** This package's version (composer.json carries it too). */
    public const VERSION = '0.1.0';

    /** @var \WeakMap<object, array<string, EmailChecker>>|null the shared checkers, by store (or the no-store mark) */
    private static ?\WeakMap $shared = null;

    /** Stands for "no store" in the map above. */
    private static ?object $noStore = null;

    /** The transport every checker made without one uses (a proxy's, or a test's); null: the SDK's cURL transport. */
    private static ?TransportInterface $transport = null;

    /**
     * @param array<string, mixed>                               $config    settings; missing ones from EV_* and the defaults
     * @param (\Closure(string, string, array<string, string>): void)|null $log writes a line (level, message, fields);
     *                                                                      default: PHP's error_log()
     * @param TransportInterface|null                            $transport replaces the SDK's cURL transport (a proxy, a test)
     * @param array<string, string>|null                         $env       the environment (default: the process's)
     */
    public static function create(
        #[\SensitiveParameter] array $config = [],
        ?Store $store = null,
        ?\Closure $log = null,
        ?TransportInterface $transport = null,
        #[\SensitiveParameter] ?array $env = null,
    ): EmailChecker {
        $settings = Settings::resolve($config, $env);
        $log ??= static function (string $level, string $message): void {
            error_log('[' . $level . '] ' . $message);
        };
        $transport ??= self::$transport ?? new CurlTransport();

        return new EmailChecker(
            $settings,
            $settings['cache'] ? $store : null,
            static function (string $message, array $context) use ($log, $settings): void {
                $log($settings['logLevel'], $message, $context);
            },
            static fn (#[\SensitiveParameter] string $key, string $origin): Client => new Client(
                apiKey: $key,
                baseUrl: $origin,
                timeout: $settings['clientTimeout'],
                // a visitor is waiting: one attempt, never a retry (and never a second charge)
                maxRetries: 0,
                transport: new UserAgentTransport($transport),
            ),
        );
    }

    /**
     * The process's checker for these settings and this store (made on first use), so every rule and validator on
     * the same key, origin and store shares one memory and one pause.
     *
     * @param array<string, mixed> $config
     */
    public static function shared(#[\SensitiveParameter] array $config = [], ?Store $store = null, ?\Closure $log = null): EmailChecker
    {
        $settings = Settings::resolve($config);
        $id = hash('sha256', serialize($settings));
        self::$shared ??= new \WeakMap();
        self::$noStore ??= new \stdClass();
        $owner = $store ?? self::$noStore;
        $checkers = self::$shared[$owner] ?? [];
        if (!isset($checkers[$id])) {
            if (count($checkers) >= 16) {
                array_shift($checkers);
            }
            $checkers[$id] = self::create($settings, $store, $log);
            self::$shared[$owner] = $checkers;
        }

        return $checkers[$id];
    }

    /** Sets the transport of every checker made from now on without one (a proxy; a test's stand-in), or null. */
    public static function useTransport(?TransportInterface $transport): void
    {
        self::$transport = $transport;
    }

    /** Forgets the shared checkers and the transport (tests, or a worker that reloads its settings). */
    public static function reset(): void
    {
        self::$shared = null;
        self::$transport = null;
    }
}
