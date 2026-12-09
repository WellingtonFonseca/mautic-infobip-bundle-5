<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;

/**
 * Wraps DELETE /api/infobip/numbers/{id} (InfobipApiController::deleteNumberAction).
 */
class DeleteNumberTool extends AbstractInfobipTool
{
    public function __construct(private InfobipApiController $controller, private EntityManagerInterface $em, private InfobipNumberModel $model)
    {
    }

    public function name(): string
    {
        return 'infobip_delete_number';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false];
    }

    public function description(): string
    {
        return 'WRITES (destructive). Permanently deletes one Infobip number; it cannot be undone. REFUSED while SMS templates are attached to the number: the answer lists them in "templates" (those you may view) with "templateCount", so they can be moved or deleted first. Past sends stay in the log ("sendCount" says how many reference the number). With dryRun=true (the DEFAULT) it deletes NOTHING and answers wouldDelete (true/false), templates, templateCount and sendCount. Only dryRun=false deletes. Needs delete own/other permission on the number, same as the screen.';
    }

    public function inputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id'     => ['type' => 'integer', 'minimum' => 1],
                'dryRun' => ['type' => 'boolean', 'default' => true, 'description' => 'true (default): only checks and lists templates/sends, nothing is deleted. false: really deletes.'],
            ],
            'required'             => ['id'],
            'additionalProperties' => false,
        ];
    }

    public function outputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'dryRun'        => ['type' => 'boolean'],
                'deleted'       => ['type' => 'boolean'],
                'wouldDelete'   => ['type' => 'boolean'],
                'templates'     => ['type' => 'array', 'description' => 'Templates attached to the number (only those you may view).'],
                'templateCount' => ['type' => 'integer'],
                'sendCount'     => ['type' => 'integer'],
                'number'        => ['type' => 'object'],
            ],
            'required' => ['dryRun'],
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

        $dry      = ($args['dryRun'] ?? true) === true;
        $response = $this->controller->deleteNumberAction($this->jsonRequest(['dryRun' => $dry]), $this->em, $this->model, $args['id']);

        if (409 === $response->getStatusCode()) {
            $body = json_decode((string) $response->getContent(), true);
            $body = is_array($body) ? $body : [];

            if ($dry) {
                // Dry run: the in-use answer is the useful result, not a failure.
                return $this->ok(['dryRun' => true, 'wouldDelete' => false, 'templates' => $body['templates'] ?? [], 'templateCount' => $body['templateCount'] ?? 0, 'sendCount' => $body['sendCount'] ?? 0]);
            }

            return $this->error('Infobip number is used by '.($body['templateCount'] ?? 'some').' SMS template(s) and cannot be deleted. Templates: '.json_encode($body['templates'] ?? [], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        return $this->fromApiResponse($response);
    }
}
