<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Http\Resources\Admin\FailedJob;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Domain\FailedJob\FailedJobs;
use Lvntr\StarterKit\Domain\FailedJob\Models\FailedJob;
use Lvntr\StarterKit\Support\PersonalDataMasker;

/**
 * Never carries the payload, which may hold personal data and secrets.
 *
 * @mixin FailedJob
 */
class FailedJobResource extends JsonResource
{
    private const ERROR_LENGTH = 300;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->jobName(),
            'connection' => $this->queueConnection(),
            'queue' => $this->queue,
            'failed_at' => to_api_date($this->failed_at),
            'error' => $this->masked(rtrim(Str::before(ltrim($this->exception), "\n")), self::ERROR_LENGTH),
            'can_retry' => FailedJobs::retryRefusal($this->resource) === null,
        ];
    }

    /** Masked before it is cut: half an email address is no longer recognised. */
    protected function masked(string $text, int $length): string
    {
        return mb_substr(PersonalDataMasker::maskText(mb_scrub($text, 'UTF-8')), 0, $length);
    }
}
