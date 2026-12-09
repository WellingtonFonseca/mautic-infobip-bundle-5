<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use Symfony\Component\HttpFoundation\Request;

/**
 * Wraps GET /api/infobip/sms-templates (Controller/Api/InfobipApiController::templatesAction).
 */
class ListSmsTemplatesTool extends AbstractInfobipTool
{
    public function __construct(private InfobipApiController $controller, private EntityManagerInterface $em)
    {
    }

    public function name(): string
    {
        return 'infobip_list_sms_templates';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true];
    }

    public function description(): string
    {
        return 'Read-only. List the Infobip SMS templates the user may view: id, name, description, numberId, text (with placeholders), published. Optional filters: search, numberId, published (0/1), orderBy/orderByDir, page and limit (default 30, max 100). Writes nothing. Only the entries the user has permission to view are returned.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => [
                'search'     => ['type' => 'string', 'description' => 'Case-insensitive text found in name, description or text.'],
                'numberId'   => ['type' => 'integer', 'minimum' => 1],
                'published'  => ['type' => 'integer', 'enum' => [0, 1]],
                'orderBy'    => ['type' => 'string', 'enum' => ['name', 'id', 'numberId', 'published'], 'default' => 'name'],
                'orderByDir' => ['type' => 'string', 'enum' => ['asc', 'desc'], 'default' => 'asc'],
                'page'       => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
                'limit'      => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 30],
            ], 'additionalProperties' => false];
    }

    public function outputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => ['total' => ['type' => 'integer'], 'page' => ['type' => 'integer'], 'limit' => ['type' => 'integer'], 'templates' => ['type' => 'array', 'items' => ['type' => 'object']]],
            'required'   => ['total', 'templates'],
        ];
    }

    public function call(array $args): array
    {
        if ($message = $this->unknownArguments($args, ['search','numberId','published','orderBy','orderByDir','page','limit'])) {
            return $this->error($message);
        }

                $query = [];
        foreach (['search', 'orderBy', 'orderByDir'] as $key) {
            if (isset($args[$key])) {
                if (!is_string($args[$key])) {
                    return $this->error('"'.$key.'" must be a string.');
                }
                $query[$key] = $args[$key];
            }
        }
        foreach (['page', 'limit', 'numberId'] as $key) {
            if ($message = $this->positiveInt($args, $key)) {
                return $this->error($message);
            }
            if (isset($args[$key])) {
                $query[$key] = $args[$key];
            }
        }
        if (isset($args['published'])) {
            if (!in_array($args['published'], [0, 1], true)) {
                return $this->error('"published" must be 0 or 1.');
            }
            $query['published'] = $args['published'];
        }
        if (isset($args['limit']) && $args['limit'] > 100) {
            return $this->error('"limit" must be at most 100.');
        }
        if (isset($args['orderByDir']) && !in_array($args['orderByDir'], ['asc', 'desc'], true)) {
            return $this->error('"orderByDir" must be asc or desc.');
        }

        return $this->fromApiResponse($this->controller->templatesAction($this->em, new Request($query)));
    }
}
