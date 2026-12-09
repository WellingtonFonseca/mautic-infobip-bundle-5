<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Mcp;

use MauticPlugin\MauticMcpBundle\Mcp\Tool\AnnotatedToolInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Shared answer shapes of the Infobip MCP tools. Loaded only when MauticMcpBundle is installed (see Config/services.php), because
 * AnnotatedToolInterface belongs to that plugin. Each tool wraps an action of Controller/Api/InfobipApiController (same permissions).
 */
abstract class AbstractInfobipTool implements AnnotatedToolInterface
{
    /**
     * @param array<string, mixed> $content
     *
     * @return array<string, mixed>
     */
    protected function ok(array $content): array
    {
        return [
            'isError'           => false,
            'structuredContent' => $content,
            'content'           => [['type' => 'text', 'text' => json_encode($content, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function error(string $message): array
    {
        return ['isError' => true, 'content' => [['type' => 'text', 'text' => $message]]];
    }

    /**
     * @param array<string, mixed> $args
     * @param string[]             $allowed
     */
    protected function unknownArguments(array $args, array $allowed): ?string
    {
        $unknown = array_diff(array_keys($args), $allowed);

        return [] === $unknown ? null : 'Unknown argument: '.implode(', ', $unknown).'.';
    }

    /**
     * @param array<string, mixed> $args
     */
    protected function positiveInt(array $args, string $key): ?string
    {
        return isset($args[$key]) && (!is_int($args[$key]) || $args[$key] < 1) ? '"'.$key.'" must be a positive integer.' : null;
    }

    /**
     * The answer of an API controller action: its JSON on success, its first error message otherwise.
     *
     * @return array<string, mixed>
     */
    protected function fromApiResponse(JsonResponse $response): array
    {
        $body = json_decode((string) $response->getContent(), true);
        if (502 === $response->getStatusCode() && is_array($body) && array_key_exists('sent', $body) && !isset($body['errors'])) {
            // A send that reached the provider and failed: keep sent=false/sendId/error so the caller can see the outcome.
            return $this->ok($body);
        }

        if ($response->getStatusCode() >= 400) {
            $messages = [];
            foreach (is_array($body) && is_array($body['errors'] ?? null) ? $body['errors'] : [] as $error) {
                if (is_array($error) && isset($error['message'])) {
                    $messages[] = (isset($error['field']) && '' !== (string) $error['field'] ? $error['field'].': ' : '').$error['message'];
                }
            }

            return $this->error([] !== $messages ? implode('; ', $messages) : 'The request failed (HTTP '.$response->getStatusCode().').');
        }

        $body = is_array($body) ? $body : [];
        if (array_key_exists('changes', $body) && [] === $body['changes']) {
            $body['changes'] = (object) []; // outputSchema says object: keep {} instead of []
        }

        return $this->ok($body);
    }

    /**
     * @param array<string, mixed> $args
     */
    protected function dryRunError(array $args): ?string
    {
        return isset($args['dryRun']) && !is_bool($args['dryRun']) ? '"dryRun" must be a boolean.' : null;
    }

    /**
     * A JSON POST/PATCH/DELETE request for an API controller action (dryRun is sent explicitly, true unless the caller says false).
     *
     * @param array<string, mixed> $body
     */
    protected function jsonRequest(array $body): \Symfony\Component\HttpFoundation\Request
    {
        $body['dryRun'] = $body['dryRun'] ?? true;

        return new \Symfony\Component\HttpFoundation\Request([], [], [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body));
    }
}
