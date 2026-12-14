<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Mcp;

use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsSend;
use MauticPlugin\MauticInfobipBundle\Service\SendFilters;
use MauticPlugin\MauticInfobipBundle\Service\SendListReader;
use Symfony\Component\HttpFoundation\Request;

/**
 * Wraps GET /api/infobip/sms-sends (Controller/Api/InfobipApiController::sendsAction).
 */
class ListSmsSendsTool extends AbstractInfobipTool
{
    public function __construct(private InfobipApiController $controller, private SendListReader $reader, private SendFilters $filters)
    {
    }

    public function name(): string
    {
        return 'infobip_list_sms_sends';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true];
    }

    public function description(): string
    {
        return 'Read-only. List the Infobip SMS sends (all contacts), newest first, paged (page, limit default 30, max 100). Optional filters, all combined: campaign, template, number (ids), source (string), origin (campaign|segment|direct), status (pending|sent|delivered|failed|not_sent), search (text), from and to (dates Y-m-d in the system time zone, inclusive). Use infobip_sms_send_filter_options for the valid values. Writes nothing. Needs permission to view all Infobip sends.';
    }

    public function inputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'campaign' => ['type' => 'integer', 'minimum' => 1],
                'template' => ['type' => 'integer', 'minimum' => 1],
                'number'   => ['type' => 'integer', 'minimum' => 1],
                'source'   => ['type' => 'string'],
                'origin'   => ['type' => 'string', 'enum' => ['campaign', 'segment', 'direct']],
                'status'   => ['type' => 'string', 'enum' => SendListReader::STATUSES],
                'search'   => ['type' => 'string'],
                'from'     => ['type' => 'string', 'description' => 'Y-m-d'],
                'to'       => ['type' => 'string', 'description' => 'Y-m-d'],
                'page'     => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
                'limit'    => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 30],
            ],
            'additionalProperties' => false,
        ];
    }

    public function outputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'total' => ['type' => 'integer'],
                'page'  => ['type' => 'integer'],
                'limit' => ['type' => 'integer'],
                'sends' => ['type' => 'array', 'items' => ['type' => 'object']],
            ],
            'required' => ['total', 'page', 'limit', 'sends'],
        ];
    }

    public function call(array $args): array
    {
        if ($message = $this->unknownArguments($args, ['campaign', 'template', 'number', 'source', 'origin', 'status', 'search', 'from', 'to', 'page', 'limit'])) {
            return $this->error($message);
        }

        $query = [];
        foreach (['campaign', 'template', 'number', 'page', 'limit'] as $key) {
            if ($message = $this->positiveInt($args, $key)) {
                return $this->error($message);
            }
            if (isset($args[$key])) {
                $query[$key] = $args[$key];
            }
        }
        if (isset($args['limit']) && $args['limit'] > 100) {
            return $this->error('"limit" must be at most 100.');
        }
        foreach (['source', 'origin', 'status', 'search', 'from', 'to'] as $key) {
            if (isset($args[$key])) {
                if (!is_string($args[$key])) {
                    return $this->error('"'.$key.'" must be a string.');
                }
                $query[$key] = $args[$key];
            }
        }
        if (isset($query['status']) && !in_array($query['status'], SendListReader::STATUSES, true)) {
            return $this->error('"status" must be one of: '.implode(', ', SendListReader::STATUSES).'.');
        }
        if (isset($query['origin']) && !in_array($query['origin'], InfobipSmsSend::ORIGINS, true)) {
            return $this->error('"origin" must be one of: '.implode(', ', InfobipSmsSend::ORIGINS).'.');
        }
        foreach (['from', 'to'] as $key) {
            if (isset($query[$key]) && !isset($this->filters->fromQuery([$key => $query[$key]])[$key])) {
                return $this->error('"'.$key.'" must be a valid date Y-m-d.');
            }
        }

        return $this->fromApiResponse($this->controller->sendsAction(new Request($query), $this->reader, $this->filters));
    }
}
