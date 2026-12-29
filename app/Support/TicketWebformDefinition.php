<?php

namespace App\Support;

use App\Models\TicketType;
use Illuminate\Support\Collection;

class TicketWebformDefinition
{
    public static function fields(TicketType $type): Collection
    {
        return $type->typeFormField()->with('hardwareTypes:id')->get();
    }

    public static function revision(Collection $fields): string
    {
        $definition = $fields->map(fn ($field) => [
            $field->getAttributes(),
            $field->hardwareTypes->pluck('id')->sort()->values()->all(),
        ])->all();

        return hash('sha256', json_encode($definition, JSON_THROW_ON_ERROR));
    }

    public static function ensureCurrent(TicketType $type, mixed $revision): void
    {
        if ($revision !== null && $revision !== self::revision(self::fields($type))) {
            abort(409, 'Il webform è cambiato durante la compilazione. Ricarica la pagina e ricontrolla i campi.');
        }
    }
}
