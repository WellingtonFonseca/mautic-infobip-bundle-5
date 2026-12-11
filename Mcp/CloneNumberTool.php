<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;

/**
 * Wraps POST /api/infobip/numbers/{id}/clone (InfobipApiController::cloneNumberAction).
 */
class CloneNumberTool extends AbstractInfobipTool
{
    public function __construct(private InfobipApiController $controller, private EntityManagerInterface $em, private InfobipNumberModel $model)
    {
    }

    public function name(): string
    {
        return 'infobip_clone_number';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false];
    }

    public function description(): string
    {
        return 'WRITES. Creates an UNPUBLISHED copy of one Infobip number (name, sender, baseUrl, opt-out keywords). The API key is NOT copied (it belongs to the source number\'s owner): the copy has "hasApiKey" false and stays unpublished until someone with edit access types its own key. The key is never shown in the answer. The copy gets its own webhook token and empty tested permissions; templates are not copied. With dryRun=true (the DEFAULT) it writes NOTHING and answers the "number" that would be created. Only dryRun=false creates it (calling twice creates two copies). Needs the numbers create permission and view of the source number.';
    }

    public function inputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id'     => ['type' => 'integer', 'minimum' => 1, 'description' => 'Id of the number to copy.'],
                'dryRun' => ['type' => 'boolean', 'default' => true, 'description' => 'true (default): preview only. false: really creates the copy.'],
            ],
            'required'             => ['id'],
            'additionalProperties' => false,
        ];
    }

    public function outputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => ['dryRun' => ['type' => 'boolean'], 'number' => ['type' => 'object', 'description' => 'The copy; hasApiKey is false (key not copied). Never the key nor the webhook token.']],
            'required'   => ['dryRun', 'number'],
        ];
    }

    public function call(array $args): array
    {
        if ($message = $this->unknownArguments($args, ['id', 'dryRun'])) {
            return $this->error($message);
        }

        if (!isset($args['id']) || $message = $this->positiveInt($args, 'id')) {
            return $this->error($message ?? '"id" must be a positive integer.');
        }

        if ($message = $this->dryRunError($args)) {
            return $this->error($message);
        }

        return $this->fromApiResponse($this->controller->cloneNumberAction($this->jsonRequest(['dryRun' => $args['dryRun'] ?? true]), $this->em, $this->model, $args['id']));
    }
}
