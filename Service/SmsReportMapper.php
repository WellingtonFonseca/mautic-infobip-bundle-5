<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Service;

use MauticPlugin\MauticInfobipBundle\Event\SmsReportEvent;

/**
 * Turns one Infobip result (a delivery report posted to the webhook, or an item of the message logs) into the event the
 * rest of the system reads, so both ways in give the same event.
 */
final class SmsReportMapper
{
    /**
     * @param array<string, mixed> $result one item of the webhook's `results` or of GET /sms/3/logs `results` (same status/error shape)
     * @param ?string              $callbackData the logs do not echo callbackData: the caller that knows it passes it
     */
    public static function toEvent(int $numberId, array $result, ?string $callbackData = null): ?SmsReportEvent
    {
        $messageId = (string) ($result['messageId'] ?? '');

        if ('' === $messageId) {
            return null;
        }

        $status    = is_array($result['status'] ?? null) ? $result['status'] : [];
        $error     = is_array($result['error'] ?? null) ? $result['error'] : [];
        // Infobip's group UNDELIVERABLE is our state 'undelivered'.
        $state     = str_replace('undeliverable', 'undelivered', strtolower((string) ($status['groupName'] ?? '')));
        $errorName = '' !== (string) ($error['name'] ?? '') && 'NO_ERROR' !== $error['name'] ? (string) $error['name'] : null;
        $permanent = null !== $errorName && isset($error['permanent']) ? (bool) $error['permanent'] : null;
        $failed    = in_array($state, ['undelivered', 'expired', 'rejected'], true);

        // A failure that carries no error name is read from the status itself (e.g. EXPIRED): temporary unless Infobip says permanent.
        $name = $errorName ?? ($failed ? (string) ($status['name'] ?? '') : '');
        $kind = '' !== $name ? InfobipErrorCodes::kindOf($name, $permanent) : null;

        return new SmsReportEvent(
            $numberId,
            $messageId,
            $callbackData ?? (isset($result['callbackData']) ? (string) $result['callbackData'] : null),
            $state,
            (string) ($status['name'] ?? ''),
            $errorName,
            $permanent,
            $kind,
            '' !== $name ? InfobipErrorCodes::textKey($name) : null,
            (string) ($error['description'] ?? $status['description'] ?? ''),
            isset($result['doneAt']) ? (string) $result['doneAt'] : null,
            $result,
        );
    }
}
