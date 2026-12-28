# Changelog

## [0.1.0] - 2026-12-23

### Added

- The Yii 3 rule `DeliverableEmail` (yiisoft/validator 2: a property attribute or a rules array; `failOn`, `failOpen`,
  `message`, `skipOnEmpty`, `skipOnError`, `when`) and its handler `DeliverableEmailHandler`, with config plugin files
  (`params.php`: the settings under `email-validation/yii`; `di.php`: the checker on the app's PSR-16 cache and PSR-3
  logger, and the handler on it).
- The Yii 2 validator `DeliverableEmailValidator` (`failOn`, `failOpen`, `message`), reading
  `Yii::$app->params['emailValidation']` and the `cache` component, logging with `Yii::error()` in the category
  `email-validation`.
- A full mailbox and a `catch_all` are kept for 24 hours at most, whatever `cacheTtl` says.
- One request per address through the PHP SDK (no retry), kept in memory with an expiry (`cacheTtl`; `unknown` 60 s; a
  check that could not finish 10 s) and in the cache under a hash keyed with the API key; `unknown` never cached and
  never replacing a kept answer; values that are not one address (lists, links, invisible characters) never sent.
- Fail open on every check-time error with one log line (code, HTTP status and request id; never the address or the
  key); a pause per key and origin after 401, 402, 403 and 429; the key sent only to the US or EU origin.
