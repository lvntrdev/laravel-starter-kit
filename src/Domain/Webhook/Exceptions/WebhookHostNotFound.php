<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Webhook\Exceptions;

use Lvntr\StarterKit\Exceptions\DomainRuleException;

/**
 * The host name does not resolve right now. Unlike a refusal this may pass, so a
 * delivery is tried again. The message is translated and names only the host.
 */
class WebhookHostNotFound extends DomainRuleException {}
