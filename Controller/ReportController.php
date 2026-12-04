<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Controller;

use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Event\SmsReportEvent;
use MauticPlugin\MauticInfobipBundle\InfobipEvents;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use MauticPlugin\MauticInfobipBundle\Service\InfobipErrorCodes;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Public webhook of the SMS delivery reports (the notifyUrl sent with each message). No login: the secret token of the
 * number in the URL is the key. The report is passed on as an InfobipEvents::SMS_REPORT event, one per result.
 */
class ReportController extends AbstractController
{
    public function __construct(
        private readonly InfobipNumberModel $model,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function reportAction(Request $request, string $numberId, string $token): JsonResponse
    {
        try {
            $number = $this->model->getRepository()->find((int) $numberId);

            // Same answer for an unknown number and a wrong token: nothing to learn from it.
            if (!$number instanceof InfobipNumber || '' === (string) $number->getReportToken() || !hash_equals((string) $number->getReportToken(), $token)) {
                return new JsonResponse(null, 404);
            }

            $payload = json_decode($request->getContent(), true);

            if (!is_array($payload) || !is_array($payload['results'] ?? null)) {
                return new JsonResponse(null, 400);
            }

            foreach ($payload['results'] as $result) {
                $event = is_array($result) ? $this->toEvent((int) $number->getId(), $result) : null;

                if (null !== $event) {
                    $this->dispatcher->dispatch($event, InfobipEvents::SMS_REPORT);
                }
            }
        } catch (\Throwable $e) {
            // Transient failure: an error answer makes Infobip send the report again.
            $this->logger->error('Infobip report webhook error: '.$e->getMessage(), ['exception' => $e]);

            return new JsonResponse(null, 503);
        }

        return new JsonResponse(null, 200);
    }

    /**
     * @param array<string, mixed> $result one item of `results`
     */
    private function toEvent(int $numberId, array $result): ?SmsReportEvent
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
            isset($result['callbackData']) ? (string) $result['callbackData'] : null,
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
