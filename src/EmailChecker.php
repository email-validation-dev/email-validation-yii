<?php

declare(strict_types=1);

namespace EmailValidation\Yii;

use EmailValidation\Client;
use EmailValidation\Exception\EmailValidationException;
use EmailValidation\Status;
use EmailValidation\Yii\Cache\Store;

/**
 * Checks one address with one POST /v1/validate and decides whether it fails; the Yii 3 rule and the Yii 2 validator
 * both ask it. One request per address: the answer is kept in memory and, with a store, in the app's cache under a
 * hash keyed with the API key (never the address), so a form sent again is not charged again. In memory a definite
 * answer is kept for `cacheTtl` seconds, an unknown one for 60 seconds (asking again later is free and may know more)
 * and a check that could not finish for 10 seconds; an `unknown` answer or a failed check never replaces a definite
 * answer that is still kept. A check that cannot finish fails open by default. After 401, 402, 403 or 429 from our
 * API no request is sent for this key and origin for a while (429: its Retry-After), in memory and in the store.
 */
final class EmailChecker
{
    /** The statuses a rule may fail on (valid always passes). */
    public const FAILABLE = [Status::INVALID, Status::DISPOSABLE, Status::CATCH_ALL, Status::UNKNOWN];

    /** The verdict when the check could not finish and the rule fails closed. */
    public const UNAVAILABLE = 'unavailable';

    /** The reasons of an unknown answer that are our side's: the check could not finish. */
    private const OUR_SIDE = ['timeout', 'internal_error'];

    /** A full mailbox and a `catch_all` may soon be another answer: kept this long at most, whatever `cacheTtl` says. */
    public const ASK_AGAIN_S = 86_400;

    /** Seconds an answer read from the store is kept in memory. */
    private const STORED_MEMO_TTL = 60;

    /** Seconds an unknown answer is kept in memory (never in the store). */
    public const UNKNOWN_MEMO_TTL = 60;

    /** Seconds a check that could not finish is kept in memory: the same address in the same request waits once. */
    public const FAILED_MEMO_TTL = 10;

    /** Seconds no request is sent after 401, 402 or 403, or after a 429 without Retry-After. */
    public const PAUSE_S = 60;

    /** The longest pause a Retry-After sets, in seconds. */
    public const PAUSE_MAX_S = 3600;

    /** HTTP statuses after which this key stops sending for a while: the key, the balance or the rate. */
    public const PAUSE_ON = [401, 402, 403, 429];

    /** Answers kept in memory at most (a long-running worker must not grow without bound). */
    private const MEMO_MAX = 256;

    /** The memo's mark for a check that could not finish. */
    private const FAILED = 'failed';

    /** @var array<string, array{0: string, 1: int}> status (or FAILED) and the time it expires, by cache key */
    private array $memo = [];

    /** @var array{0: string, 1: int}|null the code that paused this key and the time the pause ends */
    private ?array $pause = null;

    /**
     * @param array<string, mixed>                          $settings the checked settings ({@see Settings::resolve()})
     * @param \Closure(string, array<string, string>): void $log      writes one line (message, its fields)
     * @param \Closure(string, string): Client              $client   builds the client for a key and the checked origin
     * @param (\Closure(): int)|null                        $clock    the time in seconds (default: time())
     */
    public function __construct(
        #[\SensitiveParameter] private readonly array $settings,
        private readonly ?Store $store,
        private readonly \Closure $log,
        private readonly \Closure $client,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /**
     * Null when the value passes; else the verdict: a failing status, or `unavailable`.
     *
     * @param list<string>|null $failOn   the statuses that fail (default: the settings' `failOn`, plus disposable when
     *                                    `blockDisposable` is on)
     * @param bool|null         $failOpen whether a check that cannot finish passes (default: the settings' `failOpen`)
     */
    public function verdict(#[\SensitiveParameter] mixed $value, ?array $failOn = null, ?bool $failOpen = null): ?string
    {
        $failOn = Settings::statuses($failOn ?? $this->defaultFailOn());
        if ($value === null) {
            return null; // empty is the required rule's decision
        }
        if (!is_string($value)) {
            // a list, a number, an object: never an address, and never sent
            return in_array(Status::INVALID, $failOn, true) ? Status::INVALID : null;
        }
        $email = trim($value);
        if ($email === '') {
            return null; // empty is the required rule's decision
        }
        if (!self::looksLikeAddress($email)) {
            return in_array(Status::INVALID, $failOn, true) ? Status::INVALID : null;
        }
        $status = $this->status($email, $failOpen ?? (bool) $this->settings['failOpen']);
        if ($status === null) {
            return null;
        }

        return in_array($status, [...$failOn, self::UNAVAILABLE], true) ? $status : null;
    }

    /**
     * Whether a trimmed value can be one address, so it is worth a request: valid UTF-8, at most 254 bytes, one `@` with
     * something on each side, no space (any Unicode space), no control or invisible format character (a zero-width space, a bidi mark), and
     * not a link (`mailto:`, `scheme://`), nor a list (a comma or semicolon).
     */
    public static function looksLikeAddress(#[\SensitiveParameter] string $email): bool
    {
        return strlen($email) <= 254
            && preg_match('/\A[^@\s\p{Z}\p{C},;]+@[^@\s\p{Z}\p{C},;]+\z/u', $email) === 1
            && preg_match('#\Amailto:|://#i', $email) !== 1;
    }

    /**
     * The form under which two addresses count as one, trimmed: before the `@` only A to Z in lower case, the domain in
     * full, but for its characters from U+0530 on (U+1E00 to U+1EFF aside): they stay as typed. A domain that then holds
     * a final sigma or is not in NFC keeps a form of its own: as typed, with a space.
     */
    public static function normalise(#[\SensitiveParameter] string $email): string
    {
        $text = trim($email);
        $at = strrpos($text, '@');
        $at = $at === false ? 0 : $at + 1;
        $upper = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $small = 'abcdefghijklmnopqrstuvwxyz';
        $name = strtr(substr($text, 0, $at), $upper, $small);
        $typed = substr($text, $at);
        if (preg_match('/\A[\x21-\x7e]+\z/', $typed) === 1) {
            return $name . strtr($typed, $upper, $small);
        }
        if (!function_exists('mb_strtolower')) {
            return $name . $typed . ' ';
        }
        $domain = preg_replace_callback(
            '/[^\x{0530}-\x{1DFF}\x{1F00}-\x{10FFFF}]+/u',
            static fn (array $part): string => mb_strtolower($part[0], 'UTF-8'),
            $typed,
        );
        if ($domain === null) {
            return $name . $typed . ' '; // no valid UTF-8
        }
        $loose = class_exists(\Normalizer::class)
            ? !\Normalizer::isNormalized($domain, \Normalizer::FORM_C)
            : preg_match('/\p{M}/u', $domain) === 1;
        $own = $loose || str_contains($domain, "\u{03C2}");

        return $name . ($own ? $typed . ' ' : $domain);
    }

    /**
     * The cache key of an address: a hash keyed with the API key, never the address itself, and not one anyone without
     * the key can recompute for a known address; another key (another tenant) or origin has other entries. Only
     * letters, digits and `_` (PSR-16 reserves `{}()/\@:`).
     */
    public function cacheKey(#[\SensitiveParameter] string $email): string
    {
        return 'email_validation_' . hash_hmac('sha256', $this->baseUrl() . '|' . self::normalise($email), $this->apiKey());
    }

    /** The store key of this key's pause (per key and origin). */
    public function pauseKey(): string
    {
        return 'email_validation_pause_' . hash_hmac('sha256', $this->baseUrl() . '|pause', $this->apiKey());
    }

    public function baseUrl(): string
    {
        return (string) $this->settings['baseUrl'];
    }

    /** The status, `unavailable` (failed closed) or null (failed open). */
    private function status(#[\SensitiveParameter] string $email, bool $failOpen): ?string
    {
        $key = $this->cacheKey($email);
        $memo = $this->memo[$key] ?? null;
        if ($memo !== null && $memo[1] > $this->now()) {
            // a check that could not finish a moment ago: no second wait, no second log line
            return $memo[0] === self::FAILED ? ($failOpen ? null : self::UNAVAILABLE) : $memo[0];
        }
        unset($this->memo[$key]);
        $cached = $this->storeGet($key);
        if ($cached !== null) {
            return $this->remember($key, $cached);
        }
        $apiKey = $this->apiKey();
        if ($apiKey === '') {
            return $this->unfinished($key, $failOpen, ['code' => 'no_api_key']);
        }
        if ($this->baseUrl() === '') {
            // a baseUrl or EV_BASE_URL set but empty or blank: never the US default (the SDKs' rule base_url_empty)
            return $this->unfinished($key, $failOpen, ['code' => 'base_url_empty']);
        }
        if (!Settings::allowedOrigin($this->baseUrl())) {
            return $this->unfinished($key, $failOpen, ['code' => 'base_url_not_allowed']);
        }
        $paused = $this->pausedBy();
        if ($paused !== null) {
            return $this->unfinished($key, $failOpen, ['code' => $paused, 'paused' => 'yes']);
        }
        try {
            // the client gets the origin Settings checked, never a value read again
            $result = ($this->client)($apiKey, $this->baseUrl())->validate($email, timeout: (int) $this->settings['timeout']);
        } catch (EmailValidationException $e) {
            // the code, HTTP status and request id only, each in our own shape: never the address, the key or the
            // API's message
            $code = self::codeOf($e->errorCode, $apiKey);
            if (in_array($e->status, self::PAUSE_ON, true)) {
                $this->pauseFor($code, $e->status === 429 && $e->retryAfter !== null ? $e->retryAfter : self::PAUSE_S);
            }

            return $this->unfinished($key, $failOpen, [
                'code' => $code,
                'status' => (string) $e->status,
                'requestId' => self::requestIdOf($e->requestId, $apiKey) ?? '-',
            ]);
        } catch (\Throwable $e) {
            // anything else on the way (a broken transport, a bad setting): the class only
            return $this->unfinished($key, $failOpen, ['code' => 'unexpected', 'class' => $e::class]);
        }
        $status = $result->status;
        if (!in_array($status, [Status::VALID, ...self::FAILABLE], true)) {
            return $this->unfinished($key, $failOpen, ['code' => 'unexpected_status', 'requestId' => self::requestIdOf($result->requestId, $apiKey) ?? '-']);
        }
        if ($status === Status::UNKNOWN && in_array($result->reason, self::OUR_SIDE, true)) {
            // our time ran out or something failed on our side: a check that could not finish, not an answer
            return $this->unfinished($key, $failOpen, ['code' => $result->reason, 'requestId' => self::requestIdOf($result->requestId, $apiKey) ?? '-']);
        }
        // an unknown answer may be known a little later, and asking again is free: kept in memory for a minute only
        if ($status !== Status::UNKNOWN) {
            $ttl = $this->cacheTtl();
            if ($status === Status::CATCH_ALL || $result->reason === 'mailbox_full') {
                $ttl = min($ttl, self::ASK_AGAIN_S);
            }
            $this->storeSet($key, $status, $ttl);

            return $this->remember($key, $status, $ttl);
        }

        return $this->remember($key, $status);
    }

    /** The code that paused this key, while the pause lasts (in memory, else in the store), else null. */
    private function pausedBy(): ?string
    {
        if ($this->pause !== null && $this->pause[1] > $this->now()) {
            return $this->pause[0];
        }
        $this->pause = null;
        $stored = $this->storeGet($this->pauseKey(), true);

        return $stored !== null && preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $stored) === 1 ? $stored : null;
    }

    private function pauseFor(string $code, int $seconds): void
    {
        $seconds = max(1, min(self::PAUSE_MAX_S, $seconds));
        $this->pause = [$code, $this->now() + $seconds];
        $this->storeSet($this->pauseKey(), $code, $seconds);
    }

    /** True when `$text` holds 12 or more characters of the key in a row: such a value is never kept. */
    public static function sharesKey(string $text, #[\SensitiveParameter] string $key): bool
    {
        $run = 12;
        if (strlen($key) < $run) {
            return $key !== '' && str_contains($text, $key);
        }
        for ($i = 0; $i + $run <= strlen($key); ++$i) {
            if (str_contains($text, substr($key, $i, $run))) {
                return true;
            }
        }

        return false;
    }

    /**
     * A request id of our shape (`req_` and letters or digits) that holds no run of the key, else null (the SDK before
     * 1.1.1 passes an answer's request id as it came).
     */
    public static function requestIdOf(mixed $value, #[\SensitiveParameter] string $key): ?string
    {
        return is_string($value) && preg_match('/\Areq_[A-Za-z0-9]{1,60}\z/', $value) === 1 && !self::sharesKey($value, $key)
            ? $value : null;
    }

    /** An error code of our shape (lowercase, digits and `_`) that holds no run of the key, else `unexpected_response`. */
    public static function codeOf(string $code, #[\SensitiveParameter] string $key): string
    {
        return preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $code) === 1 && !self::sharesKey($code, $key) ? $code : 'unexpected_response';
    }

    /** An answer from the store comes without its reason and its age: kept here for a minute, the store has the rest. */
    private function remember(string $key, string $status, int $ttl = self::STORED_MEMO_TTL): string
    {
        $ttl = match ($status) {
            Status::UNKNOWN => self::UNKNOWN_MEMO_TTL,
            self::FAILED => self::FAILED_MEMO_TTL,
            default => min($ttl, $this->cacheTtl()),
        };
        if (count($this->memo) >= self::MEMO_MAX) {
            array_shift($this->memo);
        }
        $this->memo[$key] = [$status, $this->now() + $ttl];

        return $status;
    }

    /** A kept status (never unknown), or with `$raw` any short code; null when missing, unreadable or the store fails. */
    private function storeGet(string $key, bool $raw = false): ?string
    {
        if ($this->store === null) {
            return null;
        }
        try {
            $value = $this->store->get($key);
        } catch (\Throwable) {
            return null; // a cache that fails costs a request, never the form
        }
        if (!is_string($value)) {
            return null;
        }
        if ($raw) {
            return $value;
        }

        return in_array($value, [Status::VALID, ...self::FAILABLE], true) && $value !== Status::UNKNOWN ? $value : null;
    }

    private function storeSet(string $key, string $value, int $ttl): void
    {
        if ($this->store === null) {
            return;
        }
        try {
            $this->store->set($key, $value, $ttl);
        } catch (\Throwable) {
            // a cache that fails costs a request next time, never the form
        }
    }

    /**
     * One log line: the message with its fields written in, and the fields again as context, every value a string.
     * Never the address, the key or the API's message.
     *
     * @param array<string, string> $context `code`, and `status`, `requestId`, `class` or `paused` when known
     */
    private function unfinished(string $key, bool $failOpen, array $context): ?string
    {
        $context += ['status' => '-', 'requestId' => '-'];
        $message = 'email-validation: the address could not be checked (code ' . $context['code'] . ', HTTP '
            . $context['status'] . ', request ' . $context['requestId']
            . (isset($context['class']) ? ', ' . $context['class'] : '')
            . (isset($context['paused']) ? ', paused: no request sent' : '') . '); it was '
            . ($failOpen ? 'accepted (fail open)' : 'refused (fail closed)');
        ($this->log)($message, $context);
        $this->remember($key, self::FAILED);

        return $failOpen ? null : self::UNAVAILABLE;
    }

    /** @return list<string> */
    private function defaultFailOn(): array
    {
        $statuses = array_values((array) $this->settings['failOn']);
        if ($this->settings['blockDisposable'] === true) {
            $statuses[] = Status::DISPOSABLE;
        }

        return $statuses;
    }

    private function apiKey(): string
    {
        return (string) $this->settings['apiKey'];
    }

    private function cacheTtl(): int
    {
        return (int) $this->settings['cacheTtl'];
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }

    /** @return array<string, string> never the settings (the key is one of them) */
    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl()];
    }
}
