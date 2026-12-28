<?php

declare(strict_types=1);

namespace EmailValidation\Yii\Http;

use EmailValidation\Http\Request;
use EmailValidation\Http\Response;
use EmailValidation\Http\TransportInterface;
use EmailValidation\Yii\Factory;

/**
 * Puts this package's name and version in front of the SDK's User-Agent (`email-validation-yii/<version>
 * email-validation-php/<sdk version> (PHP …)`), then hands the request, otherwise unchanged, to the real transport.
 */
final class UserAgentTransport implements TransportInterface
{
    public function __construct(private readonly TransportInterface $inner)
    {
    }

    public function send(Request $request): Response
    {
        $headers = $request->headers();
        $headers['user-agent'] = 'email-validation-yii/' . Factory::VERSION
            . (isset($headers['user-agent']) ? ' ' . $headers['user-agent'] : '');

        return $this->inner->send(new Request(
            $request->method,
            $request->url,
            $headers,
            $request->body(),
            $request->timeout,
            $request->transfer,
            $request->sink,
        ));
    }
}
