<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Webhook\Exceptions;

use Lvntr\StarterKit\Exceptions\DomainRuleException;

/**
 * The address may not receive webhooks. The message is translated and names at
 * most the host.
 */
class WebhookUrlRefused extends DomainRuleException {}
