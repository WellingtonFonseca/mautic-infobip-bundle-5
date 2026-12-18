<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Controller;

use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use MauticPlugin\MauticInfobipBundle\Service\InboundOptOut;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipEventLogEntry;
use MauticPlugin\MauticInfobipBundle\Service\Log\EventLog;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Public webhook of the SMS replies (Infobip: number > forwarding). No login: the secret token of the number in the URL
 * is the key, the same one of the report URL. A reply that is an opt-out word marks the contact Do Not Contact (sms).
 */
class InboundController extends AbstractController
{
    public function __construct(
        private readonly InfobipNumberModel $model,
        private readonly InboundOptOut $optOut,
        private readonly LoggerInterface $logger,
        private readonly ?EventLog $eventLog = null,
    ) {
    }

    public function inboundAction(Request $request, string $numberId, string $token): JsonResponse
    {
        $number = $this->model->getRepository()->find((int) $numberId);

        if (!$number instanceof InfobipNumber || '' === (string) $number->getReportToken() || !hash_equals((string) $number->getReportToken(), $token)) {
            // The token is never logged: only the number id of the URL.
            EventLog::note($this->eventLog, InfobipEventLogEntry::SOURCE_INBOUND, 'reply rejected', null, null, sprintf('unknown number or wrong token (number #%d)', (int) $numberId), true);

            return new JsonResponse(null, 403);
        }

        // Always 200 after the token: Infobip sends the same reply again on any other answer.
        $payload = json_decode($request->getContent(), true);

        foreach (is_array($payload) && is_array($payload['results'] ?? null) ? $payload['results'] : [] as $result) {
            if (!is_array($result)) {
                continue;
            }

            try {
                $this->optOut->handle($number, $result);
            } catch (\Throwable $e) {
                $this->logger->error('Infobip inbound webhook error: '.$e->getMessage(), ['exception' => $e]);
                EventLog::note($this->eventLog, InfobipEventLogEntry::SOURCE_INBOUND, 'reply failed', null, null, 'reply not processed: '.get_debug_type($e), true);
            }
        }

        return new JsonResponse(null, 200);
    }
}
