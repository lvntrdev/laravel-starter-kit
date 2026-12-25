<?php

namespace Lvntr\StarterKit\Http\Requests\Admin\Settings;

use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Lvntr\StarterKit\Domain\Setting\SettingService;

class UpdateMailSettingsRequest extends FormRequest
{
    /**
     * Password reset links leave through this server: whoever sets it can read
     * the link of any account, a `system_admin` included.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->can('settings.update') && $user->hasRole('system_admin');
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        // Blank means "keep current". A password is required when SMTP has none
        // yet, and whenever the host changes: the stored one was entered for the
        // previous host and the form never shows it. Checked for every mailer, so
        // saving the host under another mailer first does not get around it.
        $hasSecret = $this->hasEffectiveSecret('mail.password', 'mail.mailers.smtp.password');
        $passwordRules = ['nullable', 'string', 'max:255'];
        if ($hasSecret ? $this->isChangingHost() : $this->input('mailer') === 'smtp') {
            $passwordRules = ['required', ...$passwordRules];
        }

        return [
            'mailer' => ['required', 'string', 'in:smtp,sendmail,mailgun,postmark,resend,ses,log'],
            'host' => ['required_if:mailer,smtp', 'nullable', 'string', 'max:255'],
            'port' => ['required_if:mailer,smtp', 'nullable', 'integer', 'min:1', 'max:65535'],
            'username' => ['required_if:mailer,smtp', 'nullable', 'string', 'max:255'],
            'password' => $passwordRules,
            'encryption' => ['required_if:mailer,smtp', 'nullable', 'string', 'in:none,tls,ssl'],
            'from_address' => ['required', 'email', 'max:255'],
            'from_name' => ['required', 'string', 'max:255'],
            'reply_to' => ['nullable', 'email', 'max:255'],
            // 0 (or empty) = unlimited; otherwise an hourly outgoing-mail cap.
            'send_limit' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ];
    }

    private function isChangingHost(): bool
    {
        $host = $this->input('host');

        // Blank removes a stored host, and mail then goes to the .env host.
        if (! is_string($host) || trim($host) === '') {
            return trim((string) app(SettingService::class)->getValue('mail.host')) !== '';
        }

        $current = $this->effectiveValue('mail.host', 'mail.mailers.smtp.host');

        return strcasecmp(trim($host), trim((string) $current)) !== 0;
    }

    /**
     * Mirror SettingsDefaultsQuery: DB row wins, otherwise fall back to the
     * config-backed (.env) value — so the UI's `password_is_set` flag and the
     * `required` validation stay consistent when the secret lives only in env.
     */
    private function hasEffectiveSecret(string $settingPath, string $configKey): bool
    {
        $value = $this->effectiveValue($settingPath, $configKey);

        return is_string($value) ? $value !== '' : $value !== null;
    }

    private function effectiveValue(string $settingPath, string $configKey): mixed
    {
        $dbValue = app(SettingService::class)->getValue($settingPath);

        if (is_string($dbValue) ? $dbValue !== '' : $dbValue !== null) {
            return $dbValue;
        }

        return config($configKey);
    }
}
