<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Http\Resources\Admin\FailedJob;

use Illuminate\Http\Request;

/**
 * A failed job with its whole exception text.
 */
class FailedJobDetailResource extends FailedJobResource
{
    private const EXCEPTION_LENGTH = 20000;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'exception' => $this->masked($this->exception, self::EXCEPTION_LENGTH),
        ];
    }
}
