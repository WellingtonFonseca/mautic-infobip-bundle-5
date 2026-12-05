<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Controller;

use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\InfobipEvents;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use MauticPlugin\MauticInfobipBundle\Service\SmsReportMapper;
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
                $event = is_array($result) ? SmsReportMapper::toEvent((int) $number->getId(), $result) : null;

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
}
