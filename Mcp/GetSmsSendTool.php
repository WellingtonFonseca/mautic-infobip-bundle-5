<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Mcp;

use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Service\SendListReader;

/**
 * Wraps GET /api/infobip/sms-sends/{id} (Controller/Api/InfobipApiController::sendAction).
 */
class GetSmsSendTool extends AbstractInfobipTool
{
    public function __construct(private InfobipApiController $controller, private SendListReader $reader)
    {
    }

    public function name(): string
    {
        return 'infobip_get_sms_send';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true];
    }

    public function description(): string
    {
        return 'Read-only. Status of one Infobip SMS send (pending, sent, delivered, failed, not_sent) with its details, found by the plugin send id (digits) or by the Infobip message id ("id"). Writes nothing. Needs the permission to view all Infobip sends; answers an error when the send does not exist.';
    }

    public function inputSchema(): array
    {
        return [
            'type'                 => 'object',
            'properties'           => ['id' => ['type' => 'string', 'description' => 'Plugin send id (digits) or Infobip message id.']],
            'required'             => ['id'],
            'additionalProperties' => false,
        ];
    }

    public function outputSchema(): array
    {
        return ['type' => 'object', 'properties' => ['send' => ['type' => 'object']], 'required' => ['send']];
    }

    public function call(array $args): array
    {
        if ($message = $this->unknownArguments($args, ['id'])) {
            return $this->error($message);
        }

        if (!isset($args['id']) || !(is_string($args['id']) || is_int($args['id'])) || '' === trim((string) $args['id'])) {
            return $this->error('"id" is required (send id or message id).');
        }

        return $this->fromApiResponse($this->controller->sendAction($this->reader, trim((string) $args['id'])));
    }
}
