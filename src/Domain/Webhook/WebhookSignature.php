<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Webhook;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * The symmetric (`v1`) signature of the Standard Webhooks specification.
 */
class WebhookSignature
{
    /**
     * @param  string  $secret  `whsec_` followed by the base64 of the key
     * @return string the value of the `webhook-signature` header
     */
    public static function sign(#[SensitiveParameter] string $secret, string $id, int $timestamp, string $body): string
    {
        $key = base64_decode(str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret, true);

        // An empty key would still produce a signature, one that anybody can forge.
        if ($key === false || $key === '') {
            throw new InvalidArgumentException('The signing secret is not valid.');
        }

        return 'v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $key, true));
    }
}
