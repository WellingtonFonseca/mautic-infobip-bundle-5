<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Service\InfobipSmsSender;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Wraps POST /api/infobip/numbers/{id}/send-test (InfobipApiController::sendTestNumberAction), the "Test HSM" button.
 * The REST route has no dryRun: the preview is answered here, with the same checks, and never reaches the sender.
 */
class SendTestSmsTool extends AbstractInfobipTool
{
    public function __construct(
        private InfobipApiController $controller,
        private EntityManagerInterface $em,
        private InfobipSmsSender $sender,
        private TranslatorInterface $translator,
        private CorePermissions $security,
    ) {
    }

    public function name(): string
    {
        return 'infobip_send_test_sms';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => true];
    }

    public function description(): string
    {
        return 'WRITES. Sends ONE fixed test SMS through an Infobip number to a phone, same as the "Test HSM" button on the Numbers screen (the text cannot be changed; it is recorded in the send log with source "test"). With dryRun=true (the DEFAULT) it sends and records NOTHING: it only runs the checks and answers the phone (normalized) and text that would go out. Only dryRun=false really sends (to an external service, a real SMS to a real phone, cannot be undone; each call sends a new SMS): show the preview and confirm with the user first. The number must be published. Needs edit access to the number. Check "ok" in the result: if Infobip refuses the SMS, ok=false and "message" holds the reason. Does not need a contact.';
    }

    public function inputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id'     => ['type' => 'integer', 'minimum' => 1, 'description' => 'Infobip number id (see infobip_list_numbers).'],
                'phone'  => ['type' => 'string', 'description' => 'Destination phone with country code, 8-15 digits (optional leading +; spaces, dots, dashes and parentheses are ignored).'],
                'dryRun' => ['type' => 'boolean', 'default' => true, 'description' => 'true (default): preview only, nothing is sent. false: really sends the SMS.'],
            ],
            'required'             => ['id', 'phone'],
            'additionalProperties' => false,
        ];
    }

    public function outputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'dryRun'    => ['type' => 'boolean'],
                'ok'        => ['type' => 'boolean'],
                'message'   => ['type' => ['string', 'null']],
                'messageId' => ['type' => ['string', 'null']],
                'phone'     => ['type' => 'string'],
                'text'      => ['type' => 'string'],
            ],
            'required' => ['dryRun', 'ok'],
        ];
    }

    public function call(array $args): array
    {
        if ($message = $this->unknownArguments($args, ['id', 'phone', 'dryRun'])) {
            return $this->error($message);
        }

        if (!isset($args['id']) || $message = $this->positiveInt($args, 'id')) {
            return $this->error($message ?? '"id" must be a positive integer.');
        }

        if (!isset($args['phone']) || !is_string($args['phone'])) {
            return $this->error('"phone" is required and must be a string.');
        }

        if ($message = $this->dryRunError($args)) {
            return $this->error($message);
        }

        $dry = $args['dryRun'] ?? true;

        if (!$dry) {
            $response = $this->controller->sendTestNumberAction($this->jsonRequest(['phone' => $args['phone'], 'dryRun' => false]), $this->em, $this->sender, $this->translator, $args['id']);

            if ($response->getStatusCode() >= 400) {
                return $this->fromApiResponse($response);
            }

            $body  = json_decode((string) $response->getContent(), true);
            $phone = preg_replace('/[\s().-]+/', '', $args['phone']);

            return $this->ok(['dryRun' => false, 'phone' => ltrim((string) $phone, '+'), 'text' => $this->translator->trans('mautic.infobip.number.sendtest.message')] + (is_array($body) ? $body : []));
        }

        // Preview: same checks and order as the route, without sending.
        $number = $this->em->getRepository(InfobipNumber::class)->find($args['id']);

        if (!$number instanceof InfobipNumber || !$this->security->hasEntityAccess('infobip:numbers:viewown', 'infobip:numbers:viewother', $number->getCreatedBy())) {
            return $this->error('Infobip number not found');
        }

        if (!$this->security->hasEntityAccess('infobip:numbers:editown', 'infobip:numbers:editother', $number->getCreatedBy())) {
            return $this->error('Access denied');
        }

        if (!$number->isPublished()) {
            return $this->error($this->translator->trans('mautic.infobip.number.sendtest.inactive'));
        }

        $phone = preg_replace('/[\s().-]+/', '', $args['phone']);

        if (!is_string($phone) || 1 !== preg_match('/^\+?\d{8,15}$/', $phone)) {
            return $this->error($this->translator->trans('mautic.infobip.number.sendtest.phone_invalid'));
        }

        return $this->ok(['dryRun' => true, 'ok' => true, 'message' => 'Preview only: nothing was sent. Use dryRun=false to send.', 'messageId' => null, 'phone' => ltrim($phone, '+'), 'text' => $this->translator->trans('mautic.infobip.number.sendtest.message')]);
    }
}
