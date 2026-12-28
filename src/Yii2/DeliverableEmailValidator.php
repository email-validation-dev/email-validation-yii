<?php

declare(strict_types=1);

namespace EmailValidation\Yii\Yii2;

use EmailValidation\Yii\Cache\Yii2Store;
use EmailValidation\Yii\EmailChecker;
use EmailValidation\Yii\Factory;
use EmailValidation\Yii\Messages;
use EmailValidation\Yii\Settings;
use yii\caching\CacheInterface;
use yii\db\BaseActiveRecord;
use yii\validators\Validator;

/**
 * The Yii 2 validator: fails an address our API says cannot receive email, with the verdict's own message. In a
 * model's rules():
 *
 *     ['email', 'required'],
 *     ['email', 'email'],
 *     ['email', \EmailValidation\Yii\Yii2\DeliverableEmailValidator::class],
 *     ['email', \EmailValidation\Yii\Yii2\DeliverableEmailValidator::class, 'failOn' => ['invalid', 'disposable'], 'failOpen' => false],
 *
 * The settings come from `Yii::$app->params['emailValidation']`, then the `EV_*` environment variables; answers are
 * kept in the app's `cache` component, and a check that cannot finish is logged with Yii::error() (or warning/info, by
 * `logLevel`) in the category `email-validation`. An empty value is skipped (Yii's skipOnEmpty).
 *
 * An Active Record model validates at every save. The address a record was saved with is not checked again: a user
 * whose mailbox has died since must still be able to save a new password.
 */
class DeliverableEmailValidator extends Validator
{
    /** @var list<string>|null the statuses that fail (default: the settings' `failOn`) */
    public ?array $failOn = null;

    /** Whether a check that cannot finish passes (default: the settings' `failOpen`). */
    public ?bool $failOpen = null;

    /** A checker to use instead of the app's (a test's, built on a transport that never touches the network). */
    public ?EmailChecker $checker = null;

    /** The log category of the line a failed check writes. */
    public const LOG_CATEGORY = 'email-validation';

    /** @var \WeakMap<CacheInterface, Yii2Store>|null */
    private static ?\WeakMap $stores = null;

    public function init(): void
    {
        parent::init();
        if ($this->failOn !== null) {
            // a wrong status is a mistake in the rules, found when the validator is made, not a pass
            $this->failOn = Settings::statuses($this->failOn);
        }
    }

    public function validateAttribute($model, $attribute): void
    {
        if ($model instanceof BaseActiveRecord && !$model->getIsNewRecord() && $model->hasAttribute($attribute)
            && !$model->isAttributeChanged($attribute)) {
            return;
        }
        parent::validateAttribute($model, $attribute);
    }

    /**
     * Null when the value passes, else the message (yours in `message`, or the verdict's) and its parameters.
     *
     * @return array{0: string, 1: array<string, string>}|null
     */
    protected function validateValue($value)
    {
        $verdict = $this->checker()->verdict($value, $this->failOn, $this->failOpen);
        if ($verdict === null) {
            return null;
        }

        return [Messages::for($verdict, is_string($this->message) ? $this->message : null), ['verdict' => $verdict]];
    }

    /** The checker: the one set on this validator, else the process's for the app's settings and cache. */
    private function checker(): EmailChecker
    {
        if ($this->checker !== null) {
            return $this->checker;
        }
        $app = \Yii::$app;
        $config = $app !== null && isset($app->params['emailValidation']) ? $app->params['emailValidation'] : [];
        if (!is_array($config)) {
            throw new \InvalidArgumentException('email-validation: Yii::$app->params[\'emailValidation\'] is an array of settings.');
        }
        $cache = $app !== null && $app->has('cache') ? $app->get('cache') : null;

        $store = null;
        if ($cache instanceof CacheInterface) {
            // one store per cache component, so the process's checker for it is found again
            self::$stores ??= new \WeakMap();
            $store = self::$stores[$cache] ??= new Yii2Store($cache);
        }

        return Factory::shared(
            $config,
            $store,
            static function (string $level, string $message): void {
                match ($level) {
                    'warning' => \Yii::warning($message, self::LOG_CATEGORY),
                    'info' => \Yii::info($message, self::LOG_CATEGORY),
                    default => \Yii::error($message, self::LOG_CATEGORY),
                };
            },
        );
    }
}
