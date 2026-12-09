<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Model\InfobipSmsTemplateModel;
use MauticPlugin\MauticInfobipBundle\Service\SmsTemplateUsageFinder;

/**
 * Wraps DELETE /api/infobip/sms-templates/{id} (InfobipApiController::deleteTemplateAction).
 */
class DeleteSmsTemplateTool extends AbstractInfobipTool
{
    public function __construct(private InfobipApiController $controller, private EntityManagerInterface $em, private InfobipSmsTemplateModel $model, private SmsTemplateUsageFinder $usages)
    {
    }

    public function name(): string
    {
        return 'infobip_delete_sms_template';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false];
    }

    public function description(): string
    {
        return 'WRITES (destructive). Permanently deletes one Infobip SMS template; it cannot be undone. REFUSED while a campaign uses the template (same as the screen): the answer is an error that lists the campaigns in "usages" so they can be changed first. With dryRun=true (the DEFAULT) it deletes NOTHING and answers wouldDelete (true/false) and the campaigns using it ("usages" is null when you cannot view campaigns). Only dryRun=false deletes. Past sends keep their history. Needs delete own/other permission on the template.';
    }

    public function inputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id'     => ['type' => 'integer', 'minimum' => 1],
                'dryRun' => ['type' => 'boolean', 'default' => true, 'description' => 'true (default): only checks and lists usages, nothing is deleted. false: really deletes.'],
            ],
            'required'             => ['id'],
            'additionalProperties' => false,
        ];
    }

    public function outputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => ['dryRun' => ['type' => 'boolean'], 'deleted' => ['type' => 'boolean'], 'wouldDelete' => ['type' => 'boolean'], 'usages' => ['type' => ['array', 'null']], 'template' => ['type' => 'object']],
            'required'   => ['dryRun'],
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

        $response = $this->controller->deleteTemplateAction($this->jsonRequest(['dryRun' => $args['dryRun'] ?? true]), $this->em, $this->model, $this->usages, $args['id']);

        if (409 === $response->getStatusCode()) {
            $body = json_decode((string) $response->getContent(), true);
            $body = is_array($body) ? $body : [];

            if (($args['dryRun'] ?? true) === true) {
                // Dry run: the in-use answer is the useful result, not a failure.
                return $this->ok(['dryRun' => true, 'wouldDelete' => false, 'usages' => $body['usages'] ?? null]);
            }

            $usages = $body['usages'] ?? null;
            if (!is_array($usages)) {
                $list = ' The list of campaigns is hidden (you lack permission to view campaigns).';
            } elseif ([] === $usages) {
                $list = ' No campaign could be listed.';
            } else {
                $list = ' Usages: '.json_encode($usages, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }

            return $this->error('SMS template is in use by a campaign and cannot be deleted.'.$list);
        }

        return $this->fromApiResponse($response);
    }
}
