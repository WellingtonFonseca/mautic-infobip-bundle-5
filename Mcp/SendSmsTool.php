<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\LeadBundle\Model\DoNotContact as DncModel;
use Mautic\LeadBundle\Model\LeadModel;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Service\InfobipSmsSender;
use MauticPlugin\MauticInfobipBundle\Service\Log\EventLog;
use Symfony\Component\HttpFoundation\Request;

/**
 * Wraps POST /api/infobip/sms-sends (Controller/Api/InfobipApiController::sendSmsAction).
 */
class SendSmsTool extends AbstractInfobipTool
{
    public function __construct(
        private InfobipApiController $controller,
        private EntityManagerInterface $em,
        private LeadModel $leads,
        private InfobipSmsSender $sender,
        private DncModel $dncModel,
        private EventLog $eventLog,
    ) {
    }

    public function name(): string
    {
        return 'infobip_send_sms';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => true];
    }

    public function description(): string
    {
        return 'WRITES. Sends one SMS through an Infobip number to one contact and records the send. With dryRun=true (the DEFAULT) it sends and records NOTHING: it only answers the phone and final text that would go out. Only dryRun=false really sends (to an external service; cannot be undone; each call sends a new SMS). Give "origin" (required: "campaign" or "segment", what the send is, stored on the record and filterable in infobip_list_sms_sends). Optional "source" ("api" default or "n8n") is stored on the send record. Give "text" or "templateId" (a published template of that number; variables are filled from the contact). The phone is the contact mobile/phone unless "phone" overrides it. Refused for contacts under do-not-contact for SMS. Needs edit access to the number and view access to the contact and template. Check "sent" in the result: if the provider rejects the SMS, sent=false and "error" holds the reason (the attempt is still recorded, see sendId).';
    }

    public function inputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'number'     => ['type' => 'integer', 'minimum' => 1, 'description' => 'Infobip number id (see infobip_list_numbers).'],
                'contactId'  => ['type' => 'integer', 'minimum' => 1],
                'templateId' => ['type' => 'integer', 'minimum' => 1, 'description' => 'SMS template id of that number (see infobip_list_sms_templates). Use this or "text".'],
                'text'       => ['type' => 'string', 'description' => 'Literal message text. Use this or "templateId".'],
                'phone'      => ['type' => 'string', 'description' => 'Override of the destination phone (8-15 digits). Optional.'],
                'origin'     => ['type' => 'string', 'enum' => ['campaign', 'segment'], 'description' => 'What the send is: "campaign" (campaign step) or "segment" (send to a segment).'],
                'source'     => ['type' => 'string', 'enum' => ['api', 'n8n'], 'default' => 'api', 'description' => 'Who sends: "api" (default) or "n8n" (send comes from an n8n workflow). Stored on the send record. Optional.'],
                'dryRun'     => ['type' => 'boolean', 'default' => true, 'description' => 'true (default): preview only, nothing is sent. false: really sends.'],
            ],
            'required'             => ['number', 'contactId', 'origin'],
            'additionalProperties' => false,
        ];
    }

    public function outputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'dryRun'    => ['type' => 'boolean'],
                'sent'      => ['type' => 'boolean'],
                'origin'    => ['type' => 'string'],
                'number'    => ['type' => 'integer'],
                'contactId' => ['type' => 'integer'],
                'templateId' => ['type' => ['integer', 'null']],
                'phone'     => ['type' => 'string'],
                'text'      => ['type' => 'string'],
                'sendId'    => ['type' => ['integer', 'null']],
                'messageId' => ['type' => ['string', 'null']],
                'error'     => ['type' => ['string', 'null']],
            ],
            'required' => ['dryRun', 'sent'],
        ];
    }

    public function call(array $args): array
    {
        if ($message = $this->unknownArguments($args, ['number', 'contactId', 'origin', 'templateId', 'text', 'phone', 'source', 'dryRun'])) {
            return $this->error($message);
        }

        foreach (['number', 'contactId', 'origin'] as $key) {
            if (!isset($args[$key])) {
                return $this->error('"'.$key.'" is required.');
            }
        }

        foreach (['number', 'contactId', 'templateId'] as $key) {
            if ($message = $this->positiveInt($args, $key)) {
                return $this->error($message);
            }
        }

        if (!in_array($args['origin'], ['campaign', 'segment'], true)) {
            return $this->error('"origin" must be "campaign" or "segment".');
        }

        if (isset($args['source']) && (!is_string($args['source']) || !in_array($args['source'], ['api', 'n8n'], true))) {
            return $this->error('"source" must be "api" or "n8n".');
        }

        foreach (['text', 'phone'] as $key) {
            if (isset($args[$key]) && !is_string($args[$key])) {
                return $this->error('"'.$key.'" must be a string.');
            }
        }

        if (isset($args['dryRun']) && !is_bool($args['dryRun'])) {
            return $this->error('"dryRun" must be a boolean.');
        }

        $args['dryRun'] = $args['dryRun'] ?? true;
        $request        = new Request([], [], [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($args));

        return $this->fromApiResponse($this->controller->sendSmsAction($request, $this->em, $this->leads, $this->sender, $this->dncModel, $this->eventLog));
    }
}
