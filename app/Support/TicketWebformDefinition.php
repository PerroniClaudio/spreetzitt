<?php

namespace App\Support;

use App\Models\TicketType;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class TicketWebformDefinition
{
    public static function fields(TicketType $type): Collection
    {
        return $type->typeFormField()->with('hardwareTypes:id')->get();
    }

    public static function revision(Collection $fields): string
    {
        $definition = $fields->map(function ($field) {
            $attributes = $field->getAttributes();
            if ($field->limits === null) {
                unset($attributes['limits']);
            }

            return [$attributes, $field->hardwareTypes->pluck('id')->sort()->values()->all()];
        })->all();

        return hash('sha256', json_encode($definition, JSON_THROW_ON_ERROR));
    }

    public static function validateSubmission(TicketType $type, mixed $revision, mixed $messageData, string $path = 'messageData'): void
    {
        $fields = $revision === null ? $type->typeFormField()->whereNotNull('limits')->get() : self::fields($type);
        if ($revision !== null && $revision !== self::revision($fields)) {
            abort(409, 'Il webform è cambiato durante la compilazione. Ricarica la pagina e ricontrolla i campi.');
        }

        $answers = is_array($messageData) || is_object($messageData) ? (array) $messageData : [];
        $errors = [];

        foreach ($fields as $field) {
            $label = $field->field_label;
            $violation = TicketWebformLimits::violation($field, $answers[$label] ?? null);
            if ($violation !== null) {
                $errors["$path.$label"] = "$label: $violation";
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
