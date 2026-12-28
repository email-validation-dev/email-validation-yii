<?php

declare(strict_types=1);

namespace EmailValidation\Yii\Rule;

use Attribute;
use Closure;
use EmailValidation\Yii\Settings;
use Yiisoft\Validator\DumpedRuleInterface;
use Yiisoft\Validator\Rule\Trait\SkipOnEmptyTrait;
use Yiisoft\Validator\Rule\Trait\SkipOnErrorTrait;
use Yiisoft\Validator\Rule\Trait\WhenTrait;
use Yiisoft\Validator\SkipOnEmptyInterface;
use Yiisoft\Validator\SkipOnErrorInterface;
use Yiisoft\Validator\WhenInterface;

/**
 * The Yii 3 rule (yiisoft/validator 2): fails an address our API says cannot receive email, with the verdict's own
 * message. One POST /v1/validate per address ({@see \EmailValidation\Yii\EmailChecker}); a check that cannot finish
 * passes unless `failOpen` is false.
 *
 *     #[Required, Email, DeliverableEmail]
 *     public string $email = '';
 *
 *     new DeliverableEmail(failOn: ['invalid', 'disposable'], failOpen: false)
 *
 * The message parameters are `{property}`, `{Property}` and `{verdict}`; never the address.
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final class DeliverableEmail implements DumpedRuleInterface, SkipOnErrorInterface, WhenInterface, SkipOnEmptyInterface
{
    use SkipOnEmptyTrait;
    use SkipOnErrorTrait;
    use WhenTrait;

    /** @var list<string>|null */
    private readonly ?array $failOn;

    /**
     * @param list<string>|null $failOn   the statuses that fail (default: the settings' `failOn`, plus disposable with
     *                                    `blockDisposable`): any of invalid, disposable, catch_all, unknown
     * @param bool|null         $failOpen whether a check that cannot finish passes (default: the settings' `failOpen`)
     * @param string|null       $message  one message for every verdict (default: the verdict's own, {@see \EmailValidation\Yii\Messages})
     */
    public function __construct(
        ?array $failOn = null,
        private readonly ?bool $failOpen = null,
        private readonly ?string $message = null,
        bool|callable|null $skipOnEmpty = null,
        private bool $skipOnError = false,
        private ?Closure $when = null,
    ) {
        // a wrong status is a mistake in the rules, found when the rule is made, not a pass
        $this->failOn = $failOn === null ? null : Settings::statuses($failOn);
        $this->skipOnEmpty = $skipOnEmpty;
    }

    /** @return list<string>|null */
    public function getFailOn(): ?array
    {
        return $this->failOn;
    }

    public function getFailOpen(): ?bool
    {
        return $this->failOpen;
    }

    public function getMessage(): ?string
    {
        return $this->message;
    }

    public function getName(): string
    {
        return self::class;
    }

    /** @return array<string, mixed> */
    public function getOptions(): array
    {
        return [
            'failOn' => $this->failOn,
            'failOpen' => $this->failOpen,
            'message' => $this->message,
            'skipOnEmpty' => $this->getSkipOnEmptyOption(),
            'skipOnError' => $this->skipOnError,
        ];
    }

    public function getHandler(): string
    {
        return DeliverableEmailHandler::class;
    }
}
