<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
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
        private CorePermissions $security,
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
        return 'WRITES (small). "Test connection" of one Infobip number, same as the button on the Numbers screen. Calls Infobip (external service) with the number API key to check which permissions the key has (probe requests, incl. an empty POST to the send endpoint; NO SMS is sent). With dryRun=true (the DEFAULT) the probe runs but nothing is saved on the number ("saved": false); the answer shows what would be saved. With dryRun=false, when the user has edit access to the number AND the check itself worked, the tested permission flags are SAVED on the number ("saved": true); with view access only they are not saved. Safe to repeat. Answers dryRun, ok (all checks passed), message (error text when Infobip could not be reached/authenticated), passed[] and failed[] (check names), badges (per permission: green/red/gray) and saved. The API key is never returned. Needs view access to the number.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => ['id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Infobip number id (see infobip_list_numbers).'], 'dryRun' => ['type' => 'boolean', 'default' => true, 'description' => 'true (default): run the probe but do not save the permission flags. false: save them (needs edit access).']], 'required' => ['id'], 'additionalProperties' => false];
    }

    public function outputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'dryRun'  => ['type' => 'boolean'],
                'ok'      => ['type' => 'boolean'],
                'message' => ['type' => ['string', 'null']],
                'passed'  => ['type' => 'array', 'items' => ['type' => 'string']],
                'failed'  => ['type' => 'array', 'items' => ['type' => 'string']],
                'badges'  => ['type' => ['object', 'null']],
                'saved'   => ['type' => 'boolean'],
            ],
            'required' => ['dryRun', 'ok', 'saved'],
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

        if (!($args['dryRun'] ?? true)) {
            $response = $this->controller->testNumberAction($this->em, $this->model, $this->client, $this->translator, $args['id']);

            if ($response->getStatusCode() >= 400) {
                return $this->fromApiResponse($response);
            }

            $body = json_decode((string) $response->getContent(), true);

            return $this->ok(['dryRun' => false] + (is_array($body) ? $body : []));
        }

        // Preview: same probe and answer as the route, without saving.
        $number = $this->em->getRepository(InfobipNumber::class)->find($args['id']);

        if (!$number instanceof InfobipNumber || !$this->security->hasEntityAccess('infobip:numbers:viewown', 'infobip:numbers:viewother', $number->getCreatedBy())) {
            return $this->error('Infobip number not found');
        }

        $result = $this->client->checkPermissions($number);
        $flags  = $result['flags'] + $number->getPermissions();
        $trans  = fn (string $key): string => $this->translator->trans($key);
        $badges = [];

        foreach (InfobipNumber::PERMISSIONS as $name) {
            $badges[$name] = match ($flags[$name] ?? null) {
                true    => 'green',
                false   => 'red',
                default => 'gray',
            };
        }

        return $this->ok([
            'dryRun'  => true,
            'ok'      => null === $result['error'] && [] === $result['failed'],
            'message' => null !== $result['error'] ? $trans($result['error']) : null,
            'passed'  => array_map($trans, $result['passed']),
            'failed'  => array_map($trans, $result['failed']),
            'badges'  => null === $result['error'] ? $badges : null,
            'saved'   => false,
        ]);
    }
}
