<?php

declare(strict_types=1);

namespace EmailValidation\Yii;

use EmailValidation\Status;

/**
 * The package's settings: your values (Yii 3 params `email-validation/yii`, Yii 2 `Yii::$app->params['emailValidation']`
 * or a Factory call), then the `EV_*` environment variables, then the defaults. A mistake in a setting throws an
 * InvalidArgumentException that names the setting (never its value: the key is one of them), except the origin: one
 * that is not ours makes every check fail open, without a request, with the code `base_url_not_allowed`, and one that
 * is set but empty or blank (from your values or a present `EV_BASE_URL`) the same with `base_url_empty`: only an
 * absent or null `baseUrl` is the US origin (the SDKs' rule), so an EU app's empty variable never sends to the US.
 */
final class Settings
{
    /** The only origins the key is sent to (plain http only to this machine, for a local stub). */
    public const ORIGINS = ['https://api.email-validation.org', 'https://api-eu.email-validation.org'];

    /** The defaults; `apiKey`, `baseUrl`, `blockDisposable` and `failOpen` read an `EV_*` variable first. */
    public const DEFAULTS = [
        'apiKey' => '',
        'baseUrl' => self::ORIGINS[0],
        'failOn' => [Status::INVALID],
        'blockDisposable' => false,
        'failOpen' => true,
        'timeout' => 5,
        'clientTimeout' => 8,
        'cache' => true,
        'cacheTtl' => 3600,
        'logLevel' => 'error',
    ];

    /** The settings an environment variable can give. */
    public const ENV = [
        'apiKey' => 'EV_API_KEY',
        'baseUrl' => 'EV_BASE_URL',
        'blockDisposable' => 'EV_BLOCK_DISPOSABLE',
        'failOpen' => 'EV_FAIL_OPEN',
    ];

    /** Seconds the API may spend on a check (the API vocabulary: `validate_timeout_s`). */
    public const API_TIMEOUT = [5, 15];

    /** The longest the app waits for an answer, in milliseconds (whole milliseconds, 1 to 60000). */
    public const CLIENT_TIMEOUT_MAX_MS = 60000;

    /** The log levels a failed check may be written at (PSR-3 names; Yii 2 has error, warning and info). */
    public const LOG_LEVELS = ['error', 'warning', 'info'];

    /**
     * @param array<string, mixed>       $config your values; a null or missing one takes the environment's, then the default
     * @param array<string, string>|null $env    the environment (default: $_ENV, $_SERVER, then getenv())
     *
     * @return array<string, mixed> every setting, checked
     *
     * @throws \InvalidArgumentException on an unknown setting or a value of the wrong kind
     */
    public static function resolve(#[\SensitiveParameter] array $config, #[\SensitiveParameter] ?array $env = null): array
    {
        foreach (array_keys($config) as $name) {
            if (!array_key_exists($name, self::DEFAULTS)) {
                throw new \InvalidArgumentException('email-validation: unknown setting ' . self::name($name) . '; the settings are ' . implode(', ', array_keys(self::DEFAULTS)) . '.');
            }
        }
        $settings = [];
        foreach (self::DEFAULTS as $name => $default) {
            $value = $config[$name] ?? null;
            if ($value === null && isset(self::ENV[$name])) {
                // a present but blank EV_BASE_URL is kept (blank), never the US default: base_url_empty
                $value = self::env(self::ENV[$name], $env, $name === 'baseUrl');
            }
            $settings[$name] = $value ?? $default;
        }

        $settings['apiKey'] = self::text($settings['apiKey'], 'apiKey');
        $url = self::text($settings['baseUrl'], 'baseUrl');
        // '' (set but empty or blank) stays '': EmailChecker sends nothing (base_url_empty); only null was the default
        $settings['baseUrl'] = rtrim($url, '/');
        if (!is_array($settings['failOn']) || !array_is_list($settings['failOn'])) {
            throw new \InvalidArgumentException('email-validation: failOn is a list of statuses, e.g. [\'invalid\', \'catch_all\'].');
        }
        $settings['failOn'] = self::statuses($settings['failOn']);
        foreach (['blockDisposable', 'failOpen', 'cache'] as $name) {
            $settings[$name] = self::flag($settings[$name], $name);
        }
        $settings['timeout'] = self::whole($settings['timeout'], 'timeout', self::API_TIMEOUT[0], self::API_TIMEOUT[1]);
        $settings['clientTimeout'] = self::seconds($settings['clientTimeout']);
        $settings['cacheTtl'] = self::whole($settings['cacheTtl'], 'cacheTtl', 1, 31_536_000);
        if (!in_array($settings['logLevel'], self::LOG_LEVELS, true)) {
            throw new \InvalidArgumentException('email-validation: logLevel is one of ' . implode(', ', self::LOG_LEVELS) . '.');
        }

        return $settings;
    }

    /**
     * Each status once, every one a status a rule may fail on (lower case).
     *
     * @param array<mixed> $statuses
     *
     * @return list<string>
     */
    public static function statuses(array $statuses): array
    {
        foreach ($statuses as $status) {
            if (!in_array($status, EmailChecker::FAILABLE, true)) {
                throw new \InvalidArgumentException(
                    'email-validation: a rule fails only on ' . implode(', ', EmailChecker::FAILABLE) . '; got ' . (is_string($status) && preg_match('/\A[A-Za-z_]{1,20}\z/', $status) === 1 ? '"' . $status . '"' : 'a ' . get_debug_type($status)) . '.',
                );
            }
        }

        return array_values(array_unique($statuses));
    }

    /** One of our two origins, or plain http to this machine (a local stub): never the key anywhere else. */
    public static function allowedOrigin(string $url): bool
    {
        return in_array($url, self::ORIGINS, true)
            || preg_match('#\Ahttp://(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]{1,5})?\z#', $url) === 1;
    }

    /** @param array<string, string>|null $env */
    private static function env(string $name, #[\SensitiveParameter] ?array $env, bool $keepBlank = false): ?string
    {
        if ($env !== null) {
            $value = $env[$name] ?? null;
        } else {
            $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
        }

        if (!is_string($value)) {
            return null; // absent (getenv() gives false)
        }

        return trim($value) !== '' || $keepBlank ? trim($value) : null;
    }

    private static function text(mixed $value, string $name): string
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException('email-validation: ' . $name . ' is a string.');
        }

        return trim($value);
    }

    /** A bool, or "true"/"false"/"1"/"0"/"on"/"off"/"yes"/"no" (an environment variable). */
    private static function flag(mixed $value, string $name): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        $flag = is_string($value) || is_int($value) ? filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null;
        if ($flag === null) {
            throw new \InvalidArgumentException('email-validation: ' . $name . ' is true or false.');
        }

        return $flag;
    }

    private static function whole(mixed $value, string $name, int $min, int $max): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new \InvalidArgumentException("email-validation: $name is a whole number from $min to $max.");
        }

        return $value;
    }

    /** The client timeout in seconds, a whole number of milliseconds from 1 to 60000. */
    private static function seconds(mixed $value): float
    {
        $ms = is_int($value) || is_float($value) ? $value * 1000 : null;
        if ($ms === null || !is_finite((float) $ms) || abs($ms - round($ms)) > 1e-6 || round($ms) < 1 || round($ms) > self::CLIENT_TIMEOUT_MAX_MS) {
            throw new \InvalidArgumentException('email-validation: clientTimeout is seconds, in whole milliseconds from 0.001 to 60.');
        }

        return round($ms) / 1000;
    }

    /**
     * An unknown setting's name, quoted only when it is a near miss of a real one (a typo): any other name could be a
     * value put in the wrong place, the key included, and is never echoed.
     */
    private static function name(mixed $name): string
    {
        if (is_string($name) && preg_match('/\A[A-Za-z_]{1,20}\z/', $name) === 1) {
            foreach (array_keys(self::DEFAULTS) as $known) {
                if (levenshtein(strtolower($name), strtolower($known)) <= 3) {
                    return '"' . $name . '"';
                }
            }
        }

        return '(a name that is not a setting)';
    }
}
