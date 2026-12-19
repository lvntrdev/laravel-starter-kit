<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Support;

use DateTimeInterface;
use Stringable;
use Throwable;
use UnitEnum;

/**
 * Masks personal data before it is written to a log.
 *
 * Two writers route through here: {@see MaskingLogProcessor} (every Laravel log
 * channel) and the activity-log hook in `StarterKitServiceProvider`.
 *
 * Values are recognised by their KEY (`customer_phone`, `billingAddress`). Free
 * text has no key, so there only email addresses are masked: a name or a street
 * written into a sentence cannot be told apart from any other word.
 *
 * Masking is idempotent. A `stack` channel runs the processors of its member
 * channels too, so one record passes through several times.
 */
final class PersonalDataMasker
{
    public const ENABLED_DEFAULT = false;

    /** Keys whose value stays recognisable: `Ay***`, `***67`, `a***@example.com`. */
    public const PARTIAL = [
        'email', 'emails', 'e_mail', 'eposta', 'e_posta',
        'first_name', 'last_name', 'full_name', 'middle_name', 'surname', 'soyad', 'ad_soyad',
        'phone', 'phones', 'phone_number', 'mobile', 'gsm', 'telefon',
        'address', 'addresses', 'address_line', 'address_line1', 'address_line2', 'street', 'postal_code', 'zip_code', 'adres',
    ];

    /** Keys whose value is never written; only `***` is. */
    public const FULL = [
        'password', 'password_confirmation', 'token', 'secret', 'api_key', 'authorization',
        'national_id', 'identity_number', 'tckn', 'tc_no', 'tc_kimlik_no', 'passport_number',
        'birth_date', 'date_of_birth', 'birthday', 'dogum_tarihi',
        'iban', 'card_number', 'cvv', 'cvc',
    ];

    /** Keys the suffix rule would catch although they are not masked. */
    public const EXCEPT = ['ip_address', 'mac_address'];

    private const MASK = '***';

    private const MAX_DEPTH = 10;

    private const ALREADY_MASKED = '/^(?:.{0,2}\*{3}.{0,2}|.?\*{3}@\S+)$/u';

    // The lookbehind makes the engine start once per word, not once per character.
    private const EMAIL = '/(?<![\p{L}\p{N}._%+\-!#$^~])([\p{L}\p{N}._%+\-!#$^~])[\p{L}\p{N}._%+\-!#$^~]*+@([\p{L}\p{N}.\-]+\.\p{L}{2,})/u';

    public static function enabled(): bool
    {
        return (bool) config('starter-kit.log_masking.enabled', self::ENABLED_DEFAULT);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function maskArray(array $data): array
    {
        return self::walk($data, null, 0);
    }

    public static function maskText(string $text): string
    {
        if (! str_contains($text, '@')) {
            return $text;
        }

        return preg_replace(self::EMAIL, '$1'.self::MASK.'@$2', mb_scrub($text, 'UTF-8')) ?? self::MASK;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  'partial'|'full'|null  $inherited  Rule of the enclosing key: everything below `address` is an address.
     * @return array<array-key, mixed>
     */
    private static function walk(array $data, ?string $inherited, int $depth): array
    {
        foreach ($data as $key => $value) {
            $own = is_string($key) ? self::ruleFor($key) : null;
            $rule = $inherited === 'full' ? 'full' : ($own ?? $inherited);

            $data[$key] = self::maskValue($value, $rule, $depth);
        }

        return $data;
    }

    private static function maskValue(mixed $value, ?string $rule, int $depth): mixed
    {
        if ($value === null || is_bool($value) || $value === '') {
            return $value;
        }

        if (is_array($value)) {
            return $depth >= self::MAX_DEPTH ? self::MASK : self::walk($value, $rule, $depth + 1);
        }

        // Error trackers read the exception object itself, so it passes through.
        if ($value instanceof Throwable) {
            return $value;
        }

        if ($rule === 'full') {
            return self::MASK;
        }

        if (is_string($value) || is_int($value) || is_float($value)) {
            if ($rule === 'partial') {
                return self::partial((string) $value);
            }

            return is_string($value) ? self::maskText($value) : $value;
        }

        if (! is_object($value) || $value instanceof DateTimeInterface || $value instanceof UnitEnum) {
            return $value;
        }

        return self::maskObject($value, $rule, $depth);
    }

    /**
     * Monolog would serialize a model or a DTO after this point, out of reach.
     * Same output shape as its NormalizerFormatter: `{"App\\Models\\User": {...}}`.
     *
     * @return array<string, mixed>
     */
    private static function maskObject(object $value, ?string $rule, int $depth): array
    {
        try {
            $plain = $value instanceof Stringable && ! $value instanceof \JsonSerializable
                ? (string) $value
                : json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $plain = self::MASK;
        }

        return [$value::class => self::maskValue($plain, $rule, $depth + 1)];
    }

    private static function partial(string $value): string
    {
        $value = mb_scrub(trim($value), 'UTF-8');

        if (preg_match(self::ALREADY_MASKED, $value) === 1) {
            return $value;
        }

        if (filter_var($value, FILTER_VALIDATE_EMAIL) !== false) {
            return mb_substr($value, 0, 1).self::MASK.strrchr($value, '@');
        }

        $length = mb_strlen($value);

        // A phone number is recognised by its end, a name or an address by its start.
        if (preg_match('/^[\d\s()+.\/\-]+$/', $value) === 1) {
            return self::MASK.($length >= 7 ? mb_substr($value, -2) : '');
        }

        return mb_substr($value, 0, min(2, intdiv($length, 3))).self::MASK;
    }

    /**
     * @return 'partial'|'full'|null
     */
    private static function ruleFor(string $key): ?string
    {
        $key = strtolower((string) preg_replace(['/(?<=[a-z0-9])(?=[A-Z])/', '/[\s.\-]+/'], '_', $key));

        // Credentials first: no configured exception may expose one.
        if (SensitiveLogAttributes::matches($key)) {
            return 'full';
        }

        if (self::listed($key, 'except', self::EXCEPT)) {
            return null;
        }

        if (self::listed($key, 'full', self::FULL)) {
            return 'full';
        }

        return self::listed($key, 'partial', self::PARTIAL) ? 'partial' : null;
    }

    /**
     * `phone` matches `phone` and `customer_phone`, never `phone_verified_at`.
     *
     * @param  list<string>  $default
     */
    private static function listed(string $key, string $list, array $default): bool
    {
        foreach ((array) config("starter-kit.log_masking.{$list}", $default) as $name) {
            if ($key === $name || str_ends_with($key, '_'.$name)) {
                return true;
            }
        }

        return false;
    }
}
