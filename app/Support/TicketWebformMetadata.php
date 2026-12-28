<?php

namespace App\Support;

use App\Models\Ticket;
use App\Models\TicketMessage;

class TicketWebformMetadata
{
    public static function fromMessageData(mixed $messageData, iterable $hardwareLabels): ?array
    {
        if (! is_array($messageData) && ! is_object($messageData)) {
            return null;
        }

        $answers = (array) $messageData;
        $hardwareFields = [];

        foreach ($hardwareLabels as $label) {
            $value = $answers[$label] ?? null;
            if (self::isHardwareSelection($value)) {
                $hardwareFields[] = $label;
            }
        }

        if ($hardwareFields === []) {
            return null;
        }

        return ['hardware_fields' => array_values(array_unique($hardwareFields))];
    }

    public static function hardwareSelections(?TicketMessage $message, mixed $messageData): array
    {
        $labels = $message?->webform_metadata['hardware_fields'] ?? [];
        if (! is_array($labels) || (! is_object($messageData) && ! is_array($messageData))) {
            return [];
        }

        $answers = (array) $messageData;
        $selections = [];

        foreach ($labels as $label) {
            if (is_string($label) && self::isHardwareSelection($answers[$label] ?? null)) {
                $selections[$label] = $answers[$label];
            }
        }

        return $selections;
    }

    public static function hardwareDisplayValues(Ticket $ticket, ?TicketMessage $message, mixed $messageData): array
    {
        $selections = self::hardwareSelections($message, $messageData);
        if ($selections === []) {
            return [];
        }

        $associatedHardware = $ticket->hardware()->get()->keyBy('id');
        $displayValues = [];

        foreach ($selections as $label => $ids) {
            foreach ($ids as $id) {
                $hardware = $associatedHardware->get($id);
                $displayValues[$label][] = $hardware
                    ? $hardware->id.' ('.$hardware->make.' '.$hardware->model.' '.$hardware->serial_number
                        .($hardware->company_asset_number ? ' '.$hardware->company_asset_number : '')
                        .($hardware->support_label ? ' '.$hardware->support_label : '').')'
                    : $id.' (assente)';
            }
        }

        return $displayValues;
    }

    private static function isHardwareSelection(mixed $value): bool
    {
        if (! is_array($value) || $value === [] || ! array_is_list($value)) {
            return false;
        }

        foreach ($value as $id) {
            if (is_int($id) && $id > 0) {
                continue;
            }

            if (! is_string($id) || ! preg_match('/^[1-9][0-9]*$/D', $id)) {
                return false;
            }
        }

        return true;
    }
}
