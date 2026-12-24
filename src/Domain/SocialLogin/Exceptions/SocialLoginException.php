<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\SocialLogin\Exceptions;

use Illuminate\Support\Facades\Log;
use Lvntr\StarterKit\Domain\SocialLogin\Actions\ReadSocialIdentityAction;
use Lvntr\StarterKit\Domain\SocialLogin\SocialProviders;
use Lvntr\StarterKit\Exceptions\DomainRuleException;
use Throwable;

/**
 * A refused sign-in, sign-up or link. The message is translated and safe to
 * show; `$messageKey` is one of the MESSAGE_* constants on the action classes.
 */
class SocialLoginException extends DomainRuleException
{
    public function __construct(public readonly string $messageKey, string $provider)
    {
        parent::__construct((string) __($messageKey, ['provider' => SocialProviders::label($provider)]));
    }

    /**
     * An unexpected error on the way to, at or back from the provider.
     *
     * Only its type and code are logged: a Guzzle message quotes the URL and the
     * response body, a query error quotes the provider's id for the person.
     */
    public static function failed(string $provider, Throwable $cause): self
    {
        Log::warning('starter-kit: social login failed.', [
            'provider' => $provider,
            'exception' => $cause::class,
            'code' => $cause->getCode(),
        ]);

        return new self(ReadSocialIdentityAction::MESSAGE_FAILED, $provider);
    }
}
