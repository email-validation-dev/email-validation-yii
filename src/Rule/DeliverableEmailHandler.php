<?php

declare(strict_types=1);

namespace EmailValidation\Yii\Rule;

use EmailValidation\Yii\EmailChecker;
use EmailValidation\Yii\Factory;
use EmailValidation\Yii\Messages;
use Yiisoft\Validator\Exception\UnexpectedRuleException;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\RuleHandlerInterface;
use Yiisoft\Validator\RuleInterface;
use Yiisoft\Validator\ValidationContext;

/**
 * Validates a {@see DeliverableEmail}. yiisoft/validator's own resolver (SimpleRuleHandlerContainer) makes it with
 * `new`, and then it uses the process's checker built from the `EV_*` environment variables (no cache, errors to PHP's
 * log); registered in your DI config (https://email-validation.org/docs/guides/yii/) it gets the checker built from your params, cache and logger.
 */
final class DeliverableEmailHandler implements RuleHandlerInterface
{
    public function __construct(private readonly ?EmailChecker $checker = null)
    {
    }

    public function validate(#[\SensitiveParameter] mixed $value, RuleInterface $rule, ValidationContext $context): Result
    {
        if (!$rule instanceof DeliverableEmail) {
            throw new UnexpectedRuleException(DeliverableEmail::class, $rule);
        }
        $result = new Result();
        $verdict = ($this->checker ?? Factory::shared())->verdict($value, $rule->getFailOn(), $rule->getFailOpen());
        if ($verdict === null) {
            return $result;
        }

        return $result->addError(Messages::for($verdict, $rule->getMessage()), [
            'property' => $context->getTranslatedProperty(),
            'Property' => $context->getCapitalizedTranslatedProperty(),
            'verdict' => $verdict,
        ]);
    }
}
