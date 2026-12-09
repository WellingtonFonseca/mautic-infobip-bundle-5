<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Wraps POST /api/infobip/numbers (createNumberAction) when no id is given, PATCH /api/infobip/numbers/{id} (updateNumberAction) otherwise.
 */
class SaveNumberTool extends AbstractInfobipTool
{
    private const FIELDS = ['name', 'sender', 'baseUrl', 'optOutKeywords', 'isPublished'];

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
        return 'infobip_save_number';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false];
    }

    public function description(): string
    {
        return 'WRITES. Creates an Infobip number (no "id": needs name and baseUrl; it is created UNPUBLISHED and WITHOUT an API key) or updates one (with "id": only the fields you send change; the others are kept, old values are overwritten; a new baseUrl clears the tested permissions). The API key can NOT be set or read here: it is typed only on the Numbers screen of Mautic; the answer has "hasApiKey" (true/false) instead. A number without a key cannot be published (error). With dryRun=true (the DEFAULT) it validates and answers what would be saved ("number", and "changes" {field: {from, to}} on update) and writes NOTHING. Only dryRun=false saves. Sends nothing. Fields: name, sender, baseUrl, optOutKeywords, isPublished. Needs the numbers create permission, or edit own/other on the number, same as the screen.';
    }

    public function inputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id'             => ['type' => 'integer', 'minimum' => 1, 'description' => 'Number id to update. Omit to create a new number.'],
                'name'           => ['type' => 'string'],
                'sender'         => ['type' => ['string', 'null'], 'description' => 'Sender id/name shown to the contact.'],
                'baseUrl'        => ['type' => 'string', 'description' => 'Infobip API base URL of the account.'],
                'optOutKeywords' => ['type' => ['string', 'null'], 'description' => 'Keywords that opt a contact out when replied.'],
                'isPublished'    => ['type' => 'boolean', 'description' => 'Publishing needs an API key already set on the screen; false stops sends through this number.'],
                'dryRun'         => ['type' => 'boolean', 'default' => true, 'description' => 'true (default): validate and preview only, nothing is saved. false: really saves.'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function outputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'dryRun'  => ['type' => 'boolean'],
                'number'  => ['type' => 'object', 'description' => 'The number, with hasApiKey. Never the key nor the webhook token.'],
                'changes' => ['type' => 'object', 'description' => 'Update only: {field: {from, to}} of what changes (or changed).'],
            ],
            'required' => ['dryRun', 'number'],
        ];
    }

    public function call(array $args): array
    {
        if ($message = $this->unknownArguments($args, array_merge(['id', 'dryRun'], self::FIELDS))) {
            return $this->error($message);
        }

        if ($message = $this->positiveInt($args, 'id')) {
            return $this->error($message);
        }

        foreach (['name', 'sender', 'baseUrl', 'optOutKeywords'] as $key) {
            if (isset($args[$key]) && !is_string($args[$key])) {
                return $this->error('"'.$key.'" must be a string.');
            }
        }

        if (isset($args['isPublished']) && !is_bool($args['isPublished'])) {
            return $this->error('"isPublished" must be a boolean.');
        }

        if ($message = $this->dryRunError($args)) {
            return $this->error($message);
        }

        $id = $args['id'] ?? null;
        unset($args['id']);

        if (null === $id) {
            foreach (['name', 'baseUrl'] as $key) {
                if (!isset($args[$key]) || '' === $args[$key]) {
                    return $this->error('"'.$key.'" is required to create a number.');
                }
            }

            return $this->fromApiResponse($this->controller->createNumberAction($this->jsonRequest($args), $this->em, $this->model, $this->validator, $this->translator));
        }

        if (!array_intersect(self::FIELDS, array_keys($args))) {
            return $this->error('Nothing to update: send at least one field to change.');
        }

        return $this->fromApiResponse($this->controller->updateNumberAction($this->jsonRequest($args), $this->em, $this->model, $this->validator, $this->translator, $id));
    }
}
