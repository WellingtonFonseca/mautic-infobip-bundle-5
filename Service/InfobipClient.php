<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Service;

use GuzzleHttp\Client;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;

/**
 * Talks to Infobip with the account of one InfobipNumber (its Base URL and its key, `Authorization: App <key>`).
 * The key is never logged, never put in a message and never returned.
 */
class InfobipClient
{
    /** Read-only and light: the balance of the account. */
    public const TEST_PATH = '/account/1/balance';

    public function __construct(private readonly InfobipNumberModel $model)
    {
    }

    /**
     * @return array{ok: bool, status: ?int, message: string}
     *
     * `message` is a translation key (mautic.infobip.number.test.*).
     */
    public function testConnection(InfobipNumber $number): array
    {
        $key = $this->model->decryptApiKey($number);

        if ('' === $key || '' === (string) $number->getBaseUrl()) {
            return ['ok' => false, 'status' => null, 'message' => 'mautic.infobip.number.test.incomplete'];
        }

        // The saved Base URL may carry a path (e.g. the full SMS endpoint pasted from Infobip's docs): only scheme, host and port count.
        $parts  = parse_url((string) $number->getBaseUrl());
        $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');

        try {
            $response = (new Client(['timeout' => 10, 'connect_timeout' => 5, 'http_errors' => false, 'allow_redirects' => false]))->request(
                'GET',
                $origin.self::TEST_PATH,
                ['headers' => ['Authorization' => 'App '.$key, 'Accept' => 'application/json']]
            );
        } catch (\Throwable) {
            // The exception text can carry the URL: only a fixed message goes out.
            return ['ok' => false, 'status' => null, 'message' => 'mautic.infobip.number.test.unreachable'];
        }

        $status = $response->getStatusCode();

        if ($status >= 200 && $status < 300) {
            return ['ok' => true, 'status' => $status, 'message' => 'mautic.infobip.number.test.ok'];
        }

        // 403 = Infobip authenticated the key but it has no balance scope (common for SMS-only keys): the key works.
        if (403 === $status) {
            return ['ok' => true, 'status' => $status, 'message' => 'mautic.infobip.number.test.forbidden'];
        }

        $message = match (true) {
            401 === $status => 'mautic.infobip.number.test.unauthorized',
            404 === $status => 'mautic.infobip.number.test.not_found',
            default         => 'mautic.infobip.number.test.error',
        };

        return ['ok' => false, 'status' => $status, 'message' => $message];
    }
}
