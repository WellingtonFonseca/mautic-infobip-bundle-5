<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Service\SmsTemplateUsageFinder;

/**
 * Wraps GET /api/infobip/sms-templates/{id} (Controller/Api/InfobipApiController::templateAction).
 */
class GetSmsTemplateTool extends AbstractInfobipTool
{
    public function __construct(private InfobipApiController $controller, private EntityManagerInterface $em, private SmsTemplateUsageFinder $usages)
    {
    }

    public function name(): string
    {
        return 'infobip_get_sms_template';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true];
    }

    public function description(): string
    {
        return 'Read-only. Get one Infobip SMS template by id: name, description, text, numberId, numberName, published, variables, placeholders, permission flags (canEdit, canDelete) and campaignUsages (the campaigns that use it; null when the user cannot view campaigns). Writes nothing. Needs permission to view that template; answers an error when it does not exist or is not visible.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => ['id' => ['type' => 'integer', 'minimum' => 1]], 'required' => ['id'], 'additionalProperties' => false];
    }

    public function outputSchema(): array
    {
        return ['type' => 'object', 'properties' => ['template' => ['type' => 'object']], 'required' => ['template']];
    }

    public function call(array $args): array
    {
        if ($message = $this->unknownArguments($args, ['id'])) {
            return $this->error($message);
        }

        if (!isset($args['id']) || $message = $this->positiveInt($args, 'id')) {
            return $this->error($message ?? '"id" must be a positive integer.');
        }

        return $this->fromApiResponse($this->controller->templateAction($this->em, $this->usages, $args['id']));
    }
}
