<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use MauticPlugin\MauticInfobipBundle\Service\InfobipClient;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Wraps POST /api/infobip/numbers/{id}/test (InfobipApiController::testNumberAction), the "Test connection" button.
 */
class TestNumberTool extends AbstractInfobipTool
{
    public function __construct(
        private InfobipApiController $controller,
        private EntityManagerInterface $em,
        private InfobipNumberModel $model,
        private InfobipClient $client,
        private TranslatorInterface $translator,
    ) {
    }

    public function name(): string
    {
        return 'infobip_test_number';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => true];
    }

    public function description(): string
    {
        return 'WRITES (small). "Test connection" of one Infobip number, same as the button on the Numbers screen. Calls Infobip (external service) with the number API key to check which permissions the key has (read-only requests; NO SMS is sent). When the user has edit access to the number AND the check itself worked, the tested permission flags are SAVED on the number ("saved": true); with view access only they are not saved ("saved": false). There is NO dryRun: the call always runs. Safe to repeat. Answers ok (all checks passed), message (error text when Infobip could not be reached/authenticated), passed[] and failed[] (check names), badges (per permission: green/red/gray) and saved. The API key is never returned. Needs view access to the number.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => ['id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Infobip number id (see infobip_list_numbers).']], 'required' => ['id'], 'additionalProperties' => false];
    }

    public function outputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'ok'      => ['type' => 'boolean'],
                'message' => ['type' => ['string', 'null']],
                'passed'  => ['type' => 'array', 'items' => ['type' => 'string']],
                'failed'  => ['type' => 'array', 'items' => ['type' => 'string']],
                'badges'  => ['type' => ['object', 'null']],
                'saved'   => ['type' => 'boolean'],
            ],
            'required' => ['ok', 'saved'],
        ];
    }

    public function call(array $args): array
    {
        if ($message = $this->unknownArguments($args, ['id'])) {
            return $this->error($message);
        }

        if (!isset($args['id']) || $message = $this->positiveInt($args, 'id')) {
            return $this->error($message ?? '"id" must be a positive integer.');
        }

        return $this->fromApiResponse($this->controller->testNumberAction($this->em, $this->model, $this->client, $this->translator, $args['id']));
    }
}
