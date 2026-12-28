# email-validation.org for Yii

A Yii 3 validation rule and a Yii 2 validator that refuse an email address that cannot receive email, with the reason,
by asking email-validation.org once per address through the official PHP SDK. If the check cannot finish (a timeout,
our API unavailable, no API key), the address is accepted and one line is logged: a sign-up form never breaks because
of us.

PHP 8.1 or newer, with yiisoft/validator 2 (Yii 3) or Yii 2.0.56 or newer. Setup guide:
https://email-validation.org/docs/guides/yii/. Tried with yiisoft/validator 2.6 and
Yii 2.0.56 and a stand-in of our API; not yet on a real site.

## How it works

- `invalid` fails by default; `disposable`, `catch_all` and `unknown` fail only when you list them (`failOn`, or
  `blockDisposable`). `valid` always passes. An `unknown` for a reason of ours (`timeout`, `internal_error`) is a check
  that could not finish: `failOpen` decides, never `failOn`.
- One POST `/v1/validate` per address. The answer is kept in memory (a definite one for `cacheTtl`, an `unknown` one
  for 60 seconds, a check that could not finish for 10 seconds) and in your app's cache under an HMAC of the origin and
  the address keyed with your API key, never the address itself. `unknown` is never cached. A later `unknown` or
  timeout never replaces a definite answer that is still kept. A form sent twice is charged once.
- No retry: a visitor is waiting, and a retry could be charged twice.
- A value that cannot be one address is refused as `invalid` without a request: a list or object, a number, a value
  with spaces, control or invisible characters (a zero-width space, a bidi mark, a no-break space), a link
  (`mailto:`, `https://`), a list of addresses (comma or semicolon), or more than 254 bytes. An empty value (null, `''`)
  passes: that is `Required`'s decision.
- After 401 (bad key), 402 (no credits), 403 (forbidden, for example a browser key used on a server:
  `forbidden_origin`) or 429 (rate limited) no request is sent for this key and origin for 60 seconds (429: its
  `Retry-After`, at most an hour), in memory and in the cache, so every process waits. The addresses pass meanwhile
  (fail open) with one log line each.
- The key is sent only to `https://api.email-validation.org` or `https://api-eu.email-validation.org` (or plain
  `http://localhost`, `127.0.0.1` or `[::1]`, for a local stub). Any other `baseUrl` sends nothing and fails open with
  the code `base_url_not_allowed`. A `baseUrl` or `EV_BASE_URL` that is set but empty or blank does the same with
  `base_url_empty` (never the US default: only an absent or null one is), so an EU app whose variable is empty sends
  nothing to the US.

## Install

1. Require the package (Composer installs the PHP SDK too):

   ```bash
   composer require email-validation/yii
   ```

2. In a Yii 3 app without yiisoft/validator, add it too: `composer require yiisoft/validator`. Yii 2 has its validators
   built in.

It needs PHP 8.1+ and the PHP SDK `email-validation/sdk` ^1.1, and works with yiisoft/validator 2 (Yii 3) and
Yii 2.0.56+. Older Yii 2 versions have [published
weaknesses](https://github.com/yiisoft/yii2/security/advisories) of high severity, in Yii itself and not in this
package: update with `composer update yiisoft/yii2`.

## The API key

Use a **server** key, never a browser key (a browser key is refused with 403 `forbidden_origin`, and the package then
pauses). Keep it in the environment (`EV_API_KEY`) or in your config's secret storage, never in a committed file. The
package never writes the key in an error, a log line or a dump (`var_dump` of the checker shows its origin only).

## Settings

| Setting | Default | Environment | Meaning |
|---|---|---|---|
| `apiKey` | `''` | `EV_API_KEY` | Your server API key. Empty: every check passes with the log code `no_api_key`. |
| `baseUrl` | `https://api.email-validation.org` | `EV_BASE_URL` | `https://api-eu.email-validation.org` for EU data residency. |
| `failOn` | `['invalid']` | | The statuses that fail: `invalid`, `disposable`, `catch_all`, `unknown`. |
| `blockDisposable` | `false` | `EV_BLOCK_DISPOSABLE` | Adds `disposable` to `failOn`. |
| `failOpen` | `true` | `EV_FAIL_OPEN` | `false`: a check that cannot finish fails with the `unavailable` message. |
| `timeout` | `5` | | Seconds our API may spend on a check (5 to 15). |
| `clientTimeout` | `8` | | Seconds your app waits for the answer (whole milliseconds, 0.001 to 60). |
| `cache` | `true` | | Keep answers in your app's cache. |
| `cacheTtl` | `3600` | | Seconds a definite answer is kept; a full mailbox and a `catch_all` 24 hours at most. |
| `logLevel` | `error` | | `error`, `warning` or `info`: the level of the line a failed check writes. |

A value you set wins; a missing or null one takes its environment variable, then the default. A mistake (an unknown
setting, a wrong type, a timeout out of range) throws an `InvalidArgumentException` that names the setting, never its
value.

## Yii 3

The package's `config/params.php` and `config/di.php` are found by yiisoft/config (`config-plugin` in
`composer.json`). Set the settings in your own params file (`config/common/params.php` in the app template):

```php
return [
    'email-validation/yii' => [
        'apiKey' => $_ENV['EV_API_KEY'] ?? null,
        'blockDisposable' => true,
    ],
];
```

`di.php` builds the checker from those params, your PSR-16 cache (`Psr\SimpleCache\CacheInterface`) and PSR-3 logger
(`Psr\Log\LoggerInterface`) when your container has them, and the handler `DeliverableEmailHandler` on it.
yiisoft/validator's default resolver makes handlers with `new`, without the container: register the handler with it
in your DI config (a file such as `config/common/di/validator.php`) so the rule uses your params, cache and logger. If your
app already defines `RuleHandlerResolverInterface`, add the handler to that definition.

```php
use EmailValidation\Yii\Rule\DeliverableEmailHandler;
use Yiisoft\Validator\RuleHandlerResolver\SimpleRuleHandlerContainer;
use Yiisoft\Validator\RuleHandlerResolverInterface;

return [
    RuleHandlerResolverInterface::class => static fn (DeliverableEmailHandler $handler) => new SimpleRuleHandlerContainer([
        DeliverableEmailHandler::class => $handler,
    ]),
];
```

Without it the handler uses one checker per process built from the `EV_*` variables, with no cache, writing to PHP's
error log.

The rule, as a property attribute or in a rules array:

```php
use EmailValidation\Yii\Rule\DeliverableEmail;
use Yiisoft\Validator\Rule\Required;

final class SignupForm
{
    #[Required]
    #[DeliverableEmail(failOn: ['invalid', 'disposable'], skipOnError: true)]
    public string $email = '';
}

$result = $validator->validate($form);
```

Options: `failOn` (replaces the settings' statuses for this rule), `failOpen` (replaces the setting for this rule),
`message` (your text, with `{property}`, `{Property}` and `{verdict}`), and yiisoft/validator's `skipOnEmpty`,
`skipOnError` and `when`. A status that cannot fail is an `InvalidArgumentException` when the rule is made.

## Yii 2

Settings in `Yii::$app->params['emailValidation']` (an array; the `EV_*` variables and defaults fill the rest). The
`cache` component, when the app has one, keeps the answers. A failed check is logged with `Yii::error()` (or
`warning`, `info`, as `logLevel` says) in the category `email-validation`.

```php
use EmailValidation\Yii\Yii2\DeliverableEmailValidator;

public function rules()
{
    return [
        [['email'], 'required'],
        [['email'], 'email'],
        [['email'], DeliverableEmailValidator::class, 'failOn' => ['invalid', 'disposable']],
    ];
}
```

Options: `failOn`, `failOpen`, `message` (with Yii's `{attribute}` and `{verdict}`), and Yii's `skipOnEmpty` (true),
`skipOnError` (true) and `when`. `validate($value, $error)` works on its own too.

With `enableAjaxValidation`, Yii 2 asks your server for the whole form at each changed field, and each new address it
checks can use a credit. Leave it off for the email field, or let the kept answers (`cache`) take the repeats.

An Active Record model validates at every save. The address a record was saved with is not checked again, so a user
whose mailbox has died since can still save a new password; a new record and a changed address are checked. A form model
(`yii\base\Model`) knows no saved address: in a form that edits a saved user, add
`'when' => fn ($form) => $form->email !== $user->email`.

## The messages

| Verdict | Message |
|---|---|
| `invalid` | This email address cannot receive email. Please check it for typos. |
| `disposable` | Please use a permanent email address, not a disposable one. |
| `catch_all` | We could not confirm that this email address can receive email. Please use another address. |
| `unknown` | We could not confirm that this email address can receive email. Please try again or use another address. |
| `unavailable` | We could not check this email address right now. Please try again in a moment. |

Set `message` on the rule or validator to replace them (and translate them).

## The log line

One line per check that could not finish, for example:

```text
email-validation: the address could not be checked (code service_unavailable, HTTP 503, request req_7Hq2LmX9cV4bN8tR1zK6wD); it was accepted (fail open)
```

It holds our error code, the HTTP status and our request id (give it to support), and never the address, the key or
the API's message. A PSR-3 logger also gets them as context (`code`, `status`, `requestId`).

## Cost and privacy

Each check is one validation on your account. The address goes only to the origin you chose (US or EU). Your app's
cache holds hashes and statuses, never addresses.

## Try it without sending any mail

Sandbox addresses answer without a real check and are free: `accepted@sandbox.email-validation.org` passes,
`no_mailbox@sandbox.email-validation.org` fails as `invalid`, `disposable@sandbox.email-validation.org` fails when
`disposable` is listed.

## Licence

Licence: MIT ([`LICENSE`](LICENSE)).
