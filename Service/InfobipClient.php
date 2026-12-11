<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Service;

use GuzzleHttp\Client;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use Symfony\Component\Routing\RouterInterface;

/**
 * Talks to Infobip with the account of one InfobipNumber (its Base URL and its key, `Authorization: App <key>`).
 * The key is never logged, never put in a message and never returned.
 */
class InfobipClient
{
    /** Read-only and light: the balance of the account. */
    public const TEST_PATH = '/account/1/balance';

    /** Infobip SMS API, send one text message. */
    public const SEND_PATH = '/sms/2/text/advanced';

    /** Permission probes (Infobip scope => path); none consumes data or sends a message. */
    /** Message ids per logs call: 25 ids of 36 characters stay far below the 2048 characters Infobip accepts in the query. */
    public const LOGS_MAX_IDS = 25;

    public const LOGS_PATH    = '/sms/3/logs?limit=1';
    // No separate reports probe: GET /sms/1/reports consumes the reports it returns (limit=0 is not proven to be ignored-safe),
    // so the reports flag is read from the logs probe, which only reads. Never call /sms/1/reports or /sms/1/inbox/reports.

    public function __construct(
        private readonly InfobipNumberModel $model,
        private readonly ?CoreParametersHelper $coreParametersHelper = null,
        private readonly ?RouterInterface $router = null,
        /** @var (callable(string): bool)|null seam for tests (a local server); default InfobipNumber::isInfobipHost */
        private readonly mixed $allowedHost = null,
    ) {
    }

    /**
     * @return array{ok: bool, status: ?int, message: string}
     *
     * `message` is a translation key (mautic.infobip.number.test.*).
     */
    public function testConnection(InfobipNumber $number): array
    {
        $key = $this->model->decryptApiKey($number);

        if ('' === $key || '' === (string) $number->getBaseUrl() || !$this->hostAllowed($number)) {
            return ['ok' => false, 'status' => null, 'message' => 'mautic.infobip.number.test.incomplete'];
        }

        $origin = $this->origin($number);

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

    /**
     * Checklist of what the key can do, with read-only probes (nothing is sent, nothing is consumed).
     *
     * @return array{error: ?string, passed: list<string>, failed: list<string>, flags: array<string, bool>}
     *
     * `error` is a translation key when the check cannot go on (no key, unreachable, key refused); `passed` and `failed`
     * are translation keys (mautic.infobip.number.perm.*); `flags` is name => bool of what the probes saw (a probe that could not verify is left out). The key never appears in the result.
     */
    public function checkPermissions(InfobipNumber $number): array
    {
        $key = $this->model->decryptApiKey($number);

        if ('' === $key || '' === (string) $number->getBaseUrl() || !$this->hostAllowed($number)) {
            return ['error' => 'mautic.infobip.number.test.incomplete', 'passed' => [], 'failed' => [], 'flags' => []];
        }

        $origin = $this->origin($number);
        $passed = [];
        $failed = [];
        $flags  = [];

        // [name, method, path, body, status that means "has the scope", optional]
        $probes = [
            ['send', 'POST', self::SEND_PATH, ['messages' => []], 400, false],
            ['logs', 'GET', self::LOGS_PATH, null, null, false],
            ['reports', 'GET', self::LOGS_PATH, null, null, false], // same read-only call as logs, see above
            ['balance', 'GET', self::TEST_PATH, null, null, true],
        ];

        foreach ($probes as [$name, $method, $path, $body, $okStatus, $optional]) {
            $status = $this->probe($origin, $key, $method, $path, $body);

            if (null === $status) {
                return ['error' => 'mautic.infobip.number.test.unreachable', 'passed' => $passed, 'failed' => $failed, 'flags' => $flags];
            }

            if (401 === $status) {
                return ['error' => 'mautic.infobip.number.test.unauthorized', 'passed' => [], 'failed' => [], 'flags' => []];
            }

            $has = $status >= 200 && $status < 300 || $status === $okStatus;

            if ($has) {
                $passed[]     = 'mautic.infobip.number.perm.'.$name;
                $flags[$name] = true;
            } elseif (403 === $status) {
                $flags[$name] = false;
                $failed[]     = 'mautic.infobip.number.perm.'.$name.'.missing'.($optional ? '_optional' : '');
            } else {
                $failed[] = 'mautic.infobip.number.perm.'.$name.'.unverified';
            }
        }

        return ['error' => null, 'passed' => $passed, 'failed' => $failed, 'flags' => $flags];
    }

    /**
     * @return ?int HTTP status, null when Infobip could not be reached
     */
    private function probe(string $origin, string $key, string $method, string $path, ?array $body): ?int
    {
        $options = ['headers' => ['Authorization' => 'App '.$key, 'Accept' => 'application/json']];

        if (null !== $body) {
            $options['json'] = $body;
        }

        try {
            return (new Client(['timeout' => 10, 'connect_timeout' => 5, 'http_errors' => false, 'allow_redirects' => false]))
                ->request($method, $origin.$path, $options)
                ->getStatusCode();
        } catch (\Throwable) {
            // The exception text can carry the URL: only the absence of a status goes out.
            return null;
        }
    }

    /**
     * Sends one SMS from the sender of the number. Never throws; the key never appears in the result.
     *
     * With a token on the number and a site_url, the message carries `notifyUrl` (the report webhook, ReportController) and
     * `callbackData` (what the sender wants back in the report, e.g. its log id).
     *
     * @return array{accepted: bool, status: ?int, messageId: ?string, error: ?string, response: string, code: ?string, request?: string}
     *
     * `code` is Infobip's status name of a refusal (e.g. REJECTED_NOT_ENOUGH_CREDITS), null when not refused by name.
     */
    public function sendSms(InfobipNumber $number, string $to, string $text, ?string $callbackData = null): array
    {
        $key = $this->model->decryptApiKey($number);

        if ('' === $key || '' === (string) $number->getBaseUrl() || !$this->hostAllowed($number)) {
            return ['accepted' => false, 'status' => null, 'messageId' => null, 'error' => 'incomplete number', 'response' => '', 'code' => null];
        }

        // The last "Test connection" saw the key without the send scope: no call to Infobip until the test is run again.
        if (!$number->isAllowed('send')) {
            return ['accepted' => false, 'status' => null, 'messageId' => null, 'error' => 'send not enabled for this key (run "Test connection" on the number)', 'response' => '', 'code' => null];
        }

        // The body only: the Authorization header is never part of what is kept.
        $payload = ['messages' => [$this->messageBody($number, $to, $text, $callbackData)]];
        $request = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        // The report token is a secret (it authenticates the webhook): the kept copy never carries it.
        $token = (string) $number->getReportToken();
        if ('' !== $token) {
            $request = str_replace([$token, rawurlencode($token)], '***', $request);
        }

        try {
            $response = (new Client(['timeout' => 10, 'connect_timeout' => 5, 'http_errors' => false, 'allow_redirects' => false]))->request(
                'POST',
                $this->origin($number).self::SEND_PATH,
                [
                    'headers' => ['Authorization' => 'App '.$key, 'Accept' => 'application/json', 'Content-Type' => 'application/json'],
                    'json'    => $payload,
                ]
            );
        } catch (\Throwable) {
            // The exception text can carry the URL: only a fixed message goes out.
            return ['accepted' => false, 'status' => null, 'messageId' => null, 'error' => 'unreachable', 'response' => '', 'code' => null, 'request' => $request];
        }

        $status = $response->getStatusCode();
        $raw    = (string) $response->getBody();
        $data   = json_decode($raw, true);
        $data   = is_array($data) ? $data : [];
        $first  = is_array($data['messages'][0] ?? null) ? $data['messages'][0] : [];
        $group  = strtoupper((string) ($first['status']['groupName'] ?? ''));
        $ok     = $status >= 200 && $status < 300 && !in_array($group, ['REJECTED', 'UNDELIVERABLE'], true);

        $error = null;
        if (!$ok) {
            $error = $first['status']['description'] ?? $data['requestError']['serviceException']['text'] ?? null;
            $error = null !== $error ? (string) $error : 'HTTP '.$status;
        }

        return [
            'accepted'  => $ok,
            'status'    => $status,
            'messageId' => isset($first['messageId']) ? (string) $first['messageId'] : null,
            'error'     => $error,
            'response'  => mb_substr($raw, 0, 2000),
            'request'   => $request,
            'code'      => !$ok && '' !== (string) ($first['status']['name'] ?? '') ? (string) $first['status']['name'] : null,
        ];
    }

    /**
     * Reads the delivery status of messages of the last 48 hours: GET /sms/3/logs filtered by messageId (read-only, nothing is
     * consumed; scope sms:manage or sms:logs:read). Never call /sms/1/reports: it hands each report out once and would steal
     * it from the webhook. Never throws; the key never appears in the result.
     *
     * @param list<string> $messageIds at most LOGS_MAX_IDS (the URL of the call is limited)
     *
     * @return array{ok: bool, status: ?int, results: list<array<string, mixed>>}
     *
     * `status` is the HTTP status (403 = the key lacks the logs scope), null when Infobip could not be reached.
     */
    public function fetchLogs(InfobipNumber $number, array $messageIds): array
    {
        $key = $this->model->decryptApiKey($number);

        if ('' === $key || '' === (string) $number->getBaseUrl() || !$this->hostAllowed($number) || [] === $messageIds) {
            return ['ok' => false, 'status' => null, 'results' => []];
        }

        try {
            $response = (new Client(['timeout' => 20, 'connect_timeout' => 5, 'http_errors' => false, 'allow_redirects' => false]))->request(
                'GET',
                $this->origin($number).'/sms/3/logs',
                [
                    'headers' => ['Authorization' => 'App '.$key, 'Accept' => 'application/json'],
                    'query'   => ['messageId' => implode(',', $messageIds), 'limit' => 1000],
                ]
            );
        } catch (\Throwable) {
            // The exception text can carry the URL: only the absence of a status goes out.
            return ['ok' => false, 'status' => null, 'results' => []];
        }

        $status = $response->getStatusCode();
        $data   = json_decode((string) $response->getBody(), true);

        if ($status < 200 || $status >= 300 || !is_array($data)) {
            return ['ok' => false, 'status' => $status, 'results' => []];
        }

        return ['ok' => true, 'status' => $status, 'results' => array_values(array_filter((array) ($data['results'] ?? []), 'is_array'))];
    }

    /**
     * @return array<string, mixed>
     */
    private function messageBody(InfobipNumber $number, string $to, string $text, ?string $callbackData): array
    {
        $message = [
            'destinations' => [['to' => $to]],
            'text'         => $text,
        ];

        // No sender on the number: no `from`, Infobip uses the default sender of the account.
        if ('' !== trim((string) $number->getSender())) {
            $message['from'] = (string) $number->getSender();
        }

        $notifyUrl = $this->reportUrl($number);

        if (null !== $notifyUrl) {
            $message['notifyUrl']         = $notifyUrl;
            $message['notifyContentType'] = 'application/json';

            if (null !== $callbackData && '' !== $callbackData) {
                $message['callbackData'] = $callbackData;
            }
        }

        return $message;
    }

    /**
     * Path only (ABSOLUTE_PATH) on the site_url: a send runs from cron, where the router has no request host.
     */
    private function reportUrl(InfobipNumber $number): ?string
    {
        $token = (string) $number->getReportToken();
        $site  = null !== $this->coreParametersHelper ? rtrim((string) $this->coreParametersHelper->get('site_url'), '/') : '';

        if (null === $this->router || '' === $token || '' === $site || null === $number->getId()) {
            return null;
        }

        return $site.$this->router->generate('mautic_infobip.sms_report', ['numberId' => $number->getId(), 'token' => $token], RouterInterface::ABSOLUTE_PATH);
    }

    /**
     * The key is never sent to a host that is not Infobip's (a legacy row or a direct DB edit could hold another one).
     */
    private function hostAllowed(InfobipNumber $number): bool
    {
        $host = parse_url((string) $number->getBaseUrl(), PHP_URL_HOST);

        if (!is_string($host)) {
            return false;
        }

        return is_callable($this->allowedHost) ? (bool) ($this->allowedHost)($host) : InfobipNumber::isInfobipHost($host);
    }

    /**
     * The saved Base URL may carry a path (e.g. the full SMS endpoint pasted from Infobip's docs): only scheme, host and port count.
     */
    private function origin(InfobipNumber $number): string
    {
        $parts = parse_url((string) $number->getBaseUrl());

        return ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}
