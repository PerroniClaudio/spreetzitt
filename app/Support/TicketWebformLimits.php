<?php

namespace App\Support;

use App\Models\TypeFormFields;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class TicketWebformLimits
{
    private const LENGTH = ['min_length', 'max_length'];

    private const NUMBER = ['min_value', 'max_value'];

    private const DATE = ['min_date', 'max_date'];

    private const DATE_RULES = ['date_format:Y-m-d', 'regex:/^(?!0000)\d{4}-\d{2}-\d{2}$/D'];

    public static function validatedConfiguration(string $type, mixed $limits): ?array
    {
        [$keys, $rules] = match ($type) {
            'text', 'textarea', 'email', 'tel', 'url' => [self::LENGTH, ['integer', 'min:1', 'max:2147483647']],
            'number' => [self::NUMBER, ['numeric']],
            'date' => [self::DATE, self::DATE_RULES],
            default => [[], []],
        };

        if ($limits === null || $keys === []) {
            return null;
        }

        [$minKey, $maxKey] = $keys;
        $data = Validator::make(['limits' => $limits], [
            'limits' => 'array:'.implode(',', $keys),
            "limits.$minKey" => ['nullable', ...$rules],
            "limits.$maxKey" => ['nullable', ...$rules],
        ])->validate()['limits'];

        $min = $data[$minKey] ?? null;
        $max = $data[$maxKey] ?? null;

        if ($type === 'number') {
            foreach ($data as $key => $value) {
                if ($value !== null && ! is_finite((float) $value)) {
                    throw ValidationException::withMessages(["limits.$key" => 'Inserisci un numero finito.']);
                }
            }
        }

        if ($min !== null && $max !== null && $min > $max) {
            throw ValidationException::withMessages(["limits.$maxKey" => 'Il limite massimo deve essere uguale o superiore al minimo.']);
        }

        return array_filter($data, fn ($value) => $value !== null) ?: null;
    }

    public static function violation(TypeFormFields $field, mixed $answer): ?string
    {
        if (! $field->limits) {
            return null;
        }

        if (is_string($answer)) {
            $answer = trim(str_replace(["\r\n", "\r"], "\n", $answer));
        }

        if ($answer === null || $answer === '') {
            return $field->required ? 'Compila questo campo.' : null;
        }

        return match ($field->field_type) {
            'text', 'textarea', 'email', 'tel', 'url' => is_string($answer)
                ? self::rangeViolation(mb_strlen($answer), $field->limits, self::LENGTH, ' caratteri')
                : 'Inserisci un testo.',
            'number' => is_numeric($answer) && is_finite((float) $answer)
                ? self::rangeViolation((float) $answer, $field->limits, self::NUMBER)
                : 'Inserisci un numero valido.',
            'date' => Validator::make(['date' => $answer], ['date' => self::DATE_RULES])->passes()
                ? self::rangeViolation($answer, $field->limits, self::DATE)
                : 'Inserisci una data valida.',
            default => null,
        };
    }

    private static function rangeViolation(int|float|string $value, array $limits, array $keys, string $unit = ''): ?string
    {
        [$minKey, $maxKey] = $keys;

        if (isset($limits[$minKey]) && $value < $limits[$minKey]) {
            $limit = $keys === self::DATE ? implode('/', array_reverse(explode('-', $limits[$minKey]))) : $limits[$minKey];

            return 'Minimo consentito: '.$limit.$unit.'.';
        }

        if (isset($limits[$maxKey]) && $value > $limits[$maxKey]) {
            $limit = $keys === self::DATE ? implode('/', array_reverse(explode('-', $limits[$maxKey]))) : $limits[$maxKey];

            return 'Massimo consentito: '.$limit.$unit.'.';
        }

        return null;
    }
}
