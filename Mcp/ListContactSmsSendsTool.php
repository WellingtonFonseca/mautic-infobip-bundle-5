<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Mcp;

use Mautic\LeadBundle\Model\LeadModel;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Service\SendListReader;
use Symfony\Component\HttpFoundation\Request;

/**
 * Wraps GET /api/infobip/contacts/{contactId}/sms-sends (Controller/Api/InfobipApiController::contactSendsAction).
 */
class ListContactSmsSendsTool extends AbstractInfobipTool
{
    public function __construct(private InfobipApiController $controller, private SendListReader $reader, private LeadModel $leads)
    {
    }

    public function name(): string
    {
        return 'infobip_list_contact_sms_sends';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true];
    }

    public function description(): string
    {
        return 'Read-only. List the Infobip SMS sends of one contact, paged ("start" offset, "limit" per page, default 30, max 100), with the status of each. Writes nothing. Needs the permission to view all Infobip sends and to view the contact; answers an error when the contact does not exist.';
    }

    public function inputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'contactId' => ['type' => 'integer', 'minimum' => 1],
                'start'     => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
                'limit'     => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 30],
            ],
            'required'             => ['contactId'],
            'additionalProperties' => false,
        ];
    }

    public function outputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'total' => ['type' => 'integer'],
                'start' => ['type' => 'integer'],
                'limit' => ['type' => 'integer'],
                'sends' => ['type' => 'array', 'items' => ['type' => 'object']],
            ],
            'required' => ['total', 'start', 'limit', 'sends'],
        ];
    }

    public function call(array $args): array
    {
        if ($message = $this->unknownArguments($args, ['contactId', 'start', 'limit'])) {
            return $this->error($message);
        }

        if (!isset($args['contactId']) || $message = $this->positiveInt($args, 'contactId')) {
            return $this->error($message ?? '"contactId" must be a positive integer.');
        }

        $query = [];
        foreach (['start' => 0, 'limit' => 1] as $key => $min) {
            if (isset($args[$key])) {
                if (!is_int($args[$key]) || $args[$key] < $min) {
                    return $this->error('"'.$key.'" must be an integer >= '.$min.'.');
                }
                $query[$key] = $args[$key];
            }
        }

        return $this->fromApiResponse($this->controller->contactSendsAction(new Request($query), $this->reader, $this->leads, $args['contactId']));
    }
}
