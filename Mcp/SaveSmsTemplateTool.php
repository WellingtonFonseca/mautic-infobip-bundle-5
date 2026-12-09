<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Model\InfobipSmsTemplateModel;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Wraps POST /api/infobip/sms-templates (createTemplateAction) when no id is given, PATCH /api/infobip/sms-templates/{id} (updateTemplateAction) otherwise.
 */
class SaveSmsTemplateTool extends AbstractInfobipTool
{
    private const FIELDS = ['name', 'description', 'infobipNumberId', 'text', 'variablesJson', 'isPublished'];

    public function __construct(
        private InfobipApiController $controller,
        private EntityManagerInterface $em,
        private InfobipSmsTemplateModel $model,
        private ValidatorInterface $validator,
        private TranslatorInterface $translator,
    ) {
    }

    public function name(): string
    {
        return 'infobip_save_sms_template';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false];
    }

    public function description(): string
    {
        return 'WRITES. Creates an Infobip SMS template (no "id": needs name, infobipNumberId and text) or updates one (with "id": only the fields you send change; the others are kept, and the old values are overwritten). With dryRun=true (the DEFAULT) it validates and answers what would be saved ("template", and "changes" {field: {from, to}} on update) and writes NOTHING. Only dryRun=false saves. Sending an SMS is a different tool (infobip_send_sms); this does not send anything. Fields: name, description, infobipNumberId (see infobip_list_numbers; the number must exist, be published and be visible to you), text (placeholders like {contactfield=firstname} are allowed), variablesJson (JSON object or string: variable defaults/fallbacks), isPublished. Needs the create permission, or edit own/other on the template, same as the screen; answers an error otherwise.';
    }

    public function inputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id'              => ['type' => 'integer', 'minimum' => 1, 'description' => 'Template id to update. Omit to create a new template.'],
                'name'            => ['type' => 'string'],
                'description'     => ['type' => ['string', 'null']],
                'infobipNumberId' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Infobip number id the template belongs to.'],
                'text'            => ['type' => 'string', 'description' => 'Message text, with optional placeholders.'],
                'variablesJson'   => ['type' => ['object', 'string', 'null'], 'description' => 'Variables of the placeholders, as a JSON object or JSON string.'],
                'isPublished'     => ['type' => 'boolean'],
                'dryRun'          => ['type' => 'boolean', 'default' => true, 'description' => 'true (default): validate and preview only, nothing is saved. false: really saves.'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function outputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'dryRun'   => ['type' => 'boolean'],
                'template' => ['type' => 'object'],
                'changes'  => ['type' => 'object', 'description' => 'Update only: {field: {from, to}} of what changes (or changed).'],
            ],
            'required' => ['dryRun', 'template'],
        ];
    }

    public function call(array $args): array
    {
        if ($message = $this->unknownArguments($args, array_merge(['id', 'dryRun'], self::FIELDS))) {
            return $this->error($message);
        }

        foreach (['id', 'infobipNumberId'] as $key) {
            if ($message = $this->positiveInt($args, $key)) {
                return $this->error($message);
            }
        }

        foreach (['name', 'text'] as $key) {
            if (isset($args[$key]) && !is_string($args[$key])) {
                return $this->error('"'.$key.'" must be a string.');
            }
        }

        if (isset($args['description']) && !is_string($args['description'])) {
            return $this->error('"description" must be a string.');
        }

        if (isset($args['variablesJson']) && !is_string($args['variablesJson']) && !is_array($args['variablesJson'])) {
            return $this->error('"variablesJson" must be a JSON object or a JSON string.');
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
            foreach (['name', 'infobipNumberId', 'text'] as $key) {
                if (!isset($args[$key]) || '' === $args[$key]) {
                    return $this->error('"'.$key.'" is required to create a template.');
                }
            }

            return $this->fromApiResponse($this->controller->createTemplateAction($this->jsonRequest($args), $this->em, $this->model, $this->validator, $this->translator));
        }

        if (!array_intersect(self::FIELDS, array_keys($args))) {
            return $this->error('Nothing to update: send at least one field to change.');
        }

        return $this->fromApiResponse($this->controller->updateTemplateAction($this->jsonRequest($args), $this->em, $this->model, $this->validator, $this->translator, $id));
    }
}
