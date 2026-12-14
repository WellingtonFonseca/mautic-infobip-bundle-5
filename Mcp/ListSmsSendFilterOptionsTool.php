<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Service\SendListReader;

/**
 * Wraps GET /api/infobip/sms-sends/filter-options (Controller/Api/InfobipApiController::sendFilterOptionsAction).
 */
class ListSmsSendFilterOptionsTool extends AbstractInfobipTool
{
    public function __construct(private InfobipApiController $controller, private SendListReader $reader, private EntityManagerInterface $em)
    {
    }

    public function name(): string
    {
        return 'infobip_sms_send_filter_options';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true];
    }

    public function description(): string
    {
        return 'Read-only. The values accepted by the filters of infobip_list_sms_sends: campaigns, templates and numbers (id + name; only the numbers and templates the user may view), sources, origins (campaign|segment|direct, id + name) and statuses. Writes nothing. Needs permission to view all Infobip sends.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
    }

    public function outputSchema(): array
    {
        return ['type' => 'object', 'properties' => ['campaigns' => ['type' => 'array'], 'templates' => ['type' => 'array'], 'numbers' => ['type' => 'array'], 'sources' => ['type' => 'array'], 'origins' => ['type' => 'array'], 'statuses' => ['type' => 'array']], 'required' => ['campaigns', 'templates', 'numbers', 'sources', 'origins', 'statuses']];
    }

    public function call(array $args): array
    {
        if ($message = $this->unknownArguments($args, [])) {
            return $this->error($message);
        }

        $response = $this->fromApiResponse($this->controller->sendFilterOptionsAction($this->reader, $this->em));
        if ($response['isError'] ?? true) {
            return $response;
        }

        $body            = $response['structuredContent'];
        $body['origins'] = array_map(
            static fn (int|string $id, string $name): array => ['id' => (string) $id, 'name' => $name],
            array_keys($this->reader->filterOptions()['origins']),
            array_values($this->reader->filterOptions()['origins'])
        );

        return $this->ok($body);
    }
}
