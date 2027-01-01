<?php

namespace Lvntr\StarterKit\Domain\Setting\DTOs;

interface SettingsPayload
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(): array;
}
