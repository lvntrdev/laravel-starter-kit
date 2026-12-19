<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Support;

use Illuminate\Contracts\Log\ContextLogProcessor;
use Monolog\LogRecord;

/**
 * Wraps the one processor Laravel attaches to EVERY log channel, so masking
 * needs no `tap` or `processors` entry in the app's `config/logging.php` and
 * also covers channels added later.
 *
 * Runs before `replace_placeholders`, which therefore interpolates masked values.
 */
final class MaskingLogProcessor implements ContextLogProcessor
{
    public function __construct(private readonly ContextLogProcessor $inner) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        $record = ($this->inner)($record);

        if (! PersonalDataMasker::enabled()) {
            return $record;
        }

        return $record->with(
            message: PersonalDataMasker::maskText($record->message),
            context: PersonalDataMasker::maskArray($record->context),
            extra: PersonalDataMasker::maskArray($record->extra),
        );
    }
}
