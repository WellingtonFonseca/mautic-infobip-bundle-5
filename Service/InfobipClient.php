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

        try {
            $response = (new Client(['timeout' => 10, 'connect_timeout' => 5, 'http_errors' => false, 'allow_redirects' => false]))->request(
                'GET',
                rtrim((string) $number->getBaseUrl(), '/').self::TEST_PATH,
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

        $message = match (true) {
            401 === $status => 'mautic.infobip.number.test.unauthorized',
            403 === $status => 'mautic.infobip.number.test.forbidden',
            404 === $status => 'mautic.infobip.number.test.not_found',
            default         => 'mautic.infobip.number.test.error',
        };

        return ['ok' => false, 'status' => $status, 'message' => $message];
    }
}
