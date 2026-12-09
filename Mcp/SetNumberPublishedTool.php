<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Wraps PATCH /api/infobip/numbers/{id} {isPublished} (InfobipApiController::updateNumberAction).
 */
class SetNumberPublishedTool extends AbstractInfobipTool
{
    public function __construct(
        private InfobipApiController $controller,
        private EntityManagerInterface $em,
        private InfobipNumberModel $model,
        private ValidatorInterface $validator,
        private TranslatorInterface $translator,
    ) {
    }

    public function name(): string
    {
        return 'infobip_set_number_published';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true];
    }

    public function description(): string
    {
        return 'WRITES. Publishes (isPublished=true) or unpublishes (false) one Infobip number; only that flag changes. WARNING: unpublishing a number STOPS all sends (and templates) that use it. Publishing a number that has no API key is refused (the key is typed only on the Numbers screen). With dryRun=true (the DEFAULT) it writes NOTHING and answers "changes" {isPublished: {from, to}} (empty when already in that state): show it and confirm before using dryRun=false, which really saves. Needs edit own/other permission on the number, same as the screen.';
    }

    public function inputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id'          => ['type' => 'integer', 'minimum' => 1],
                'isPublished' => ['type' => 'boolean'],
                'dryRun'      => ['type' => 'boolean', 'default' => true, 'description' => 'true (default): preview only. false: really saves.'],
            ],
            'required'             => ['id', 'isPublished'],
            'additionalProperties' => false,
        ];
    }

    public function outputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => ['dryRun' => ['type' => 'boolean'], 'changes' => ['type' => 'object'], 'number' => ['type' => 'object']],
            'required'   => ['dryRun', 'number'],
        ];
    }

    public function call(array $args): array
    {
        if ($message = $this->unknownArguments($args, ['id', 'isPublished', 'dryRun'])) {
            return $this->error($message);
        }

        if (!isset($args['id']) || $message = $this->positiveInt($args, 'id')) {
            return $this->error($message ?? '"id" must be a positive integer.');
        }

        if (!isset($args['isPublished']) || !is_bool($args['isPublished'])) {
            return $this->error('"isPublished" is required and must be a boolean.');
        }

        if ($message = $this->dryRunError($args)) {
            return $this->error($message);
        }

        $request = $this->jsonRequest(['isPublished' => $args['isPublished'], 'dryRun' => $args['dryRun'] ?? true]);

        return $this->fromApiResponse($this->controller->updateNumberAction($request, $this->em, $this->model, $this->validator, $this->translator, $args['id']));
    }
}
