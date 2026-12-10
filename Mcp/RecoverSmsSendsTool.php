<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Mcp;

use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Service\SmsRecoverService;

/**
 * Wraps POST /api/infobip/sms-sends/recover (InfobipApiController::recoverSendsAction), the same as the infobip:sms:recover command.
 * Permission infobip:sendsrecover:recover is checked by the route (not admin-only).
 */
class RecoverSmsSendsTool extends AbstractInfobipTool
{
    public function __construct(
        private InfobipApiController $controller,
        private SmsRecoverService $recover,
    ) {
    }

    public function name(): string
    {
        return 'infobip_recover_sms_sends';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => true];
    }

    public function description(): string
    {
        return 'WRITES (when dryRun=false). Recovers SMS sends stuck without a delivery report: asks Infobip for the status of the sends of the last maxAgeHours and applies it to the send log (fires the status-changed event), same as the infobip:sms:recover command. With dryRun=true (the DEFAULT) Infobip is NOT called and nothing changes: it only counts the candidates (candidates, numbers). Only dryRun=false calls Infobip (external service) and updates statuses: confirm with the user first. A real run does at most 10 Infobip calls per request: if "truncated" is true, call again with afterId = "nextAfterId" until truncated is false; every follow-up call MUST repeat the same maxAgeHours and dryRun=false (a different maxAgeHours or dryRun changes the candidate set and the cursor no longer matches). Answers counts only (asked, applied, unknown, calls, skippedNumbers, skippedSends, errors, remaining). Needs the "recover SMS statuses" permission of the Infobip permission matrix.';
    }

    public function inputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'maxAgeHours' => ['type' => 'integer', 'minimum' => 1, 'maximum' => SmsRecoverService::MAX_AGE_HOURS, 'default' => SmsRecoverService::MAX_AGE_HOURS, 'description' => 'Only sends from the last N hours (1 to 48).'],
                'dryRun'      => ['type' => 'boolean', 'default' => true, 'description' => 'true (default): only counts candidates, Infobip is not called. false: really recovers.'],
                'afterId'     => ['type' => 'integer', 'minimum' => 0, 'default' => 0, 'description' => 'Cursor: the nextAfterId of a truncated answer; 0 = from the start.'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function outputSchema(): array
    {
        $int = ['type' => 'integer'];

        return [
            'type'       => 'object',
            'properties' => [
                'dryRun'         => ['type' => 'boolean'],
                'maxAgeHours'    => $int,
                'candidates'     => $int,
                'numbers'        => $int,
                'asked'          => $int,
                'applied'        => $int,
                'unknown'        => $int,
                'calls'          => $int,
                'skippedNumbers' => $int,
                'skippedSends'   => $int,
                'errors'         => $int,
                'truncated'      => ['type' => 'boolean'],
                'remaining'      => $int,
                'nextAfterId'    => ['type' => ['integer', 'null']],
            ],
            'required' => ['dryRun', 'candidates'],
        ];
    }

    public function call(array $args): array
    {
        if ($message = $this->unknownArguments($args, ['maxAgeHours', 'dryRun', 'afterId'])) {
            return $this->error($message);
        }

        if (isset($args['maxAgeHours']) && (!is_int($args['maxAgeHours']) || $args['maxAgeHours'] < 1 || $args['maxAgeHours'] > SmsRecoverService::MAX_AGE_HOURS)) {
            return $this->error('"maxAgeHours" must be a whole number from 1 to 48.');
        }

        if (isset($args['afterId']) && (!is_int($args['afterId']) || $args['afterId'] < 0)) {
            return $this->error('"afterId" must be a whole number, 0 or more.');
        }

        if ($message = $this->dryRunError($args)) {
            return $this->error($message);
        }

        $body = ['dryRun' => $args['dryRun'] ?? true];
        foreach (['maxAgeHours', 'afterId'] as $key) {
            if (isset($args[$key])) {
                $body[$key] = $args[$key];
            }
        }

        return $this->fromApiResponse($this->controller->recoverSendsAction($this->jsonRequest($body), $this->recover));
    }
}
