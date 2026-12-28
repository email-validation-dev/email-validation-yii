<?php

declare(strict_types=1);

use EmailValidation\Yii\Cache\Psr16Store;
use EmailValidation\Yii\EmailChecker;
use EmailValidation\Yii\Factory;
use EmailValidation\Yii\Rule\DeliverableEmailHandler;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

/*
 * Yii 3 DI definitions (yiisoft/config gives this file $params): the checker, built once from the params
 * `email-validation/yii`, the app's PSR-16 cache and PSR-3 logger when the container has them, and the rule's handler
 * on that checker. yiisoft/validator's own resolver makes handlers with `new`, without the container: to have the
 * handler below used, register it with the resolver (https://email-validation.org/docs/guides/yii/).
 *
 * @var array $params
 */
return [
    EmailChecker::class => static function (ContainerInterface $container) use ($params): EmailChecker {
        $config = array_filter($params['email-validation/yii'] ?? [], static fn (mixed $value): bool => $value !== null);
        $logger = $container->has(LoggerInterface::class) ? $container->get(LoggerInterface::class) : null;

        return Factory::create(
            $config,
            $container->has(CacheInterface::class) ? new Psr16Store($container->get(CacheInterface::class)) : null,
            $logger instanceof LoggerInterface
                ? static function (string $level, string $message, array $context) use ($logger): void {
                    $logger->log($level, $message, $context);
                }
                : null,
        );
    },
    DeliverableEmailHandler::class => static fn (EmailChecker $checker): DeliverableEmailHandler => new DeliverableEmailHandler($checker),
];
