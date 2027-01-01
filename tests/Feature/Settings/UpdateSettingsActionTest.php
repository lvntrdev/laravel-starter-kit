<?php

use App\Models\Setting;
use Lvntr\StarterKit\Domain\Setting\Actions\UpdateSettingsAction;
use Lvntr\StarterKit\Domain\Setting\SettingService;
use Lvntr\StarterKit\Domain\Shared\DTOs\BaseDTO;
use Lvntr\StarterKit\Tests\Stubs\TestSetting;

if (! class_exists(Setting::class)) {
    class_alias(TestSetting::class, Setting::class);
}

it('persists settings from a consumer DTO with its own toArray method', function (): void {
    $dto = new readonly class('consumer-value') extends BaseDTO
    {
        public function __construct(private string $value) {}

        public static function fromArray(array $data): static
        {
            return new self($data['value']);
        }

        public function toArray(): array
        {
            return ['value' => $this->value];
        }
    };

    app(UpdateSettingsAction::class)->execute('consumer', $dto);

    expect(app(SettingService::class)->getValue('consumer.value'))->toBe('consumer-value');
});
