<?php

namespace App\Support;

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
