<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use Symfony\Component\Routing\RouterInterface;

/**
 * Wraps GET /api/infobip/numbers/{id} (Controller/Api/InfobipApiController::numberAction).
 */
class GetNumberTool extends AbstractInfobipTool
{
    public function __construct(private InfobipApiController $controller, private EntityManagerInterface $em, private RouterInterface $router)
    {
    }

    public function name(): string
    {
        return 'infobip_get_number';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true];
    }

    public function description(): string
    {
        return 'Read-only. Get one Infobip number by id: name, sender, baseUrl, published, optOutKeywords, permission flags (canEdit, canDelete), hasApiKey (boolean) and the delivery-report and inbound webhook URLs with the secret token masked. The API key and the webhook token are never returned (they can be set only in the Mautic screen). Writes nothing. Needs permission to view that number; answers an error when it does not exist or is not visible.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => ['id' => ['type' => 'integer', 'minimum' => 1]], 'required' => ['id'], 'additionalProperties' => false];
    }

    public function outputSchema(): array
    {
        return ['type' => 'object', 'properties' => ['number' => ['type' => 'object']], 'required' => ['number']];
    }

    public function call(array $args): array
    {
        if ($message = $this->unknownArguments($args, ['id'])) {
            return $this->error($message);
        }

        if (!isset($args['id']) || $message = $this->positiveInt($args, 'id')) {
            return $this->error($message ?? '"id" must be a positive integer.');
        }

        return $this->fromApiResponse($this->controller->numberAction($this->em, $this->router, $args['id']));
    }
}
