<?php

namespace App\Services\Email;

class DeliveryStatusNotification
{
    /**
     * Read the machine-readable parts of an RFC 3464 delivery status report.
     *
     * @return array{message_id: string, failures: array<string, string>}|null
     */
    public static function parse(string $mime): ?array
    {
        [$headers, $body] = self::part(str_replace("\r\n", "\n", $mime));
        $type = $headers['content-type'] ?? '';
        if (self::mediaType($type) !== 'multipart/report' ||
            ! preg_match('/;\s*report-type\s*=\s*"?(?:global-)?delivery-status"?(?=\s*(?:;|$))/i', $type) ||
            ! preg_match('/;\s*boundary\s*=\s*(?:"([^"]{1,70})"|([^;\s]{1,70}))(?=\s*(?:;|$))/i', $type, $match) ||
            (isset($headers['return-path']) && $headers['return-path'] !== '<>')) {
            return null;
        }

        $boundary = preg_quote($match[1] ?: $match[2], '~');
        $parts = preg_split("~^--{$boundary}(?:--)?[ \t]*(?:\n|$)~m", $body, 5);
        if (count($parts) < 4) {
            return null;
        }

        [$statusHeaders, $statusBody] = self::part($parts[2]);
        if (! in_array(self::mediaType($statusHeaders['content-type'] ?? ''), ['message/delivery-status', 'message/global-delivery-status'], true)) {
            return null;
        }

        $blocks = preg_split('/\n[ \t]*\n/', trim(self::decode($statusHeaders, $statusBody)));
        [$originalHeaders, $originalBody] = self::part($parts[3]);
        $original = [];
        if (in_array(self::mediaType($originalHeaders['content-type'] ?? ''), [
            'message/rfc822', 'text/rfc822-headers', 'message/global', 'message/global-headers',
        ], true)) {
            [$original] = self::part(rtrim(self::decode($originalHeaders, $originalBody))."\n\n");
        }

        $report = self::headers(array_shift($blocks));
        $messageId = $original['message-id'] ?? $report['original-message-id'] ?? '';
        if (! preg_match('/^<([^<>\s]+@[^<>\s]+)>$/D', $messageId, $id) || strlen($id[1]) > 253) {
            return null;
        }

        $failures = [];
        foreach ($blocks as $block) {
            $fields = self::headers($block);
            $status = $fields['status'] ?? '';
            if (strtolower($fields['action'] ?? '') !== 'failed' || ! preg_match('/^5\.\d{1,3}\.\d{1,3}$/D', $status)) {
                continue;
            }

            $recipient = $fields['original-recipient'] ?? $fields['final-recipient'] ?? '';
            if (preg_match('/^(?:rfc822|utf-8)\s*;\s*(.+)$/iD', $recipient, $address) &&
                strlen($address[1]) <= 254 && filter_var($address[1], FILTER_VALIDATE_EMAIL)) {
                $failures[strtolower($address[1])] = $status;
            }
        }

        return $failures ? ['message_id' => $id[1], 'failures' => $failures] : null;
    }

    private static function part(string $part): array
    {
        [$headers, $body] = explode("\n\n", ltrim($part, "\n"), 2) + ['', ''];

        return [self::headers($headers), $body];
    }

    private static function headers(string $block): array
    {
        $headers = [];
        foreach (explode("\n", preg_replace('/\n[ \t]+/', ' ', $block)) as $line) {
            if (preg_match('/^([a-z0-9-]+):\s*(.*)$/iD', $line, $match)) {
                $headers[strtolower($match[1])] ??= trim($match[2]);
            }
        }

        return $headers;
    }

    private static function mediaType(string $value): string
    {
        return strtolower(trim(explode(';', $value, 2)[0]));
    }

    private static function decode(array $headers, string $body): string
    {
        $body = match (strtolower($headers['content-transfer-encoding'] ?? '')) {
            'base64' => base64_decode($body, true) ?: '',
            'quoted-printable' => quoted_printable_decode($body),
            default => $body,
        };

        return str_replace("\r\n", "\n", $body);
    }
}
