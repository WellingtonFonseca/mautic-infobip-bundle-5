<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;

/**
 * Wraps GET /api/infobip/sms-templates (Controller/Api/InfobipApiController::templatesAction).
 */
class ListSmsTemplatesTool extends AbstractInfobipTool
{
    public function __construct(private InfobipApiController $controller, private EntityManagerInterface $em)
    {
    }

    public function name(): string
    {
        return 'infobip_list_sms_templates';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true];
    }

    public function description(): string
    {
        return 'Read-only. List the Infobip SMS templates the user may view: id, name, description, numberId, text (with placeholders), published. Writes nothing. Only the entries the user has permission to view are returned.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
    }

    public function outputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => ['total' => ['type' => 'integer'], 'templates' => ['type' => 'array', 'items' => ['type' => 'object']]],
            'required'   => ['total', 'templates'],
        ];
    }

    public function call(array $args): array
    {
        if ($message = $this->unknownArguments($args, [])) {
            return $this->error($message);
        }

        return $this->fromApiResponse($this->controller->templatesAction($this->em));
    }
}
