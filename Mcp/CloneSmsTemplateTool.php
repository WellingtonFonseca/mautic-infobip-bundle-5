<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Model\InfobipSmsTemplateModel;

/**
 * Wraps POST /api/infobip/sms-templates/{id}/clone (InfobipApiController::cloneTemplateAction).
 */
class CloneSmsTemplateTool extends AbstractInfobipTool
{
    public function __construct(private InfobipApiController $controller, private EntityManagerInterface $em, private InfobipSmsTemplateModel $model)
    {
    }

    public function name(): string
    {
        return 'infobip_clone_sms_template';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false];
    }

    public function description(): string
    {
        return 'WRITES. Creates a new, UNPUBLISHED copy of an Infobip SMS template (same number, text and variables); the original is not changed. Each call with dryRun=false creates one more copy. With dryRun=true (the DEFAULT) it writes NOTHING and answers the copy that would be created. Needs permission to view the template and to create templates, and the number must be published and visible to you, same as the screen.';
    }

    public function inputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id'     => ['type' => 'integer', 'minimum' => 1, 'description' => 'Template to copy.'],
                'dryRun' => ['type' => 'boolean', 'default' => true, 'description' => 'true (default): preview only. false: really creates the copy.'],
            ],
            'required'             => ['id'],
            'additionalProperties' => false,
        ];
    }

    public function outputSchema(): array
    {
        return ['type' => 'object', 'properties' => ['dryRun' => ['type' => 'boolean'], 'template' => ['type' => 'object']], 'required' => ['dryRun', 'template']];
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

        return $this->fromApiResponse($this->controller->cloneTemplateAction($this->jsonRequest(['dryRun' => $args['dryRun'] ?? true]), $this->em, $this->model, $args['id']));
    }
}
