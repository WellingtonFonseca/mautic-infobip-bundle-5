<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Service;

use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use MauticPlugin\MauticInfobipBundle\Service\InfobipClient;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class InfobipClientTest extends TestCase
{
    private function client(string $key): InfobipClient
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->method('decryptApiKey')->willReturn($key);

        return new InfobipClient($model, null, null, static fn (string $h): bool => true);
    }

    public function testMissingKeyIsIncompleteWithoutCallingOut(): void
    {
        $n = (new InfobipNumber())->setBaseUrl('https://xyz.api.infobip.com');
        $this->assertSame(
            ['ok' => false, 'status' => null, 'message' => 'mautic.infobip.number.test.incomplete'],
            $this->client('')->testConnection($n)
        );
    }

    public function testNonInfobipHostNeverReceivesTheKey(): void
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->method('decryptApiKey')->willReturn('secret');
        $client = new InfobipClient($model);

        foreach (['https://evil.example.com', 'https://api.infobip.com.evil.io', 'https://evilapi.infobip.com'] as $url) {
            $n = (new InfobipNumber())->setBaseUrl($url);
            $this->assertSame('mautic.infobip.number.test.incomplete', $client->testConnection($n)['message'], $url);
            $this->assertSame('mautic.infobip.number.test.incomplete', $client->checkPermissions($n)['error'], $url);
            $this->assertFalse($client->sendSms($n, '5511999999999', 'x')['accepted'], $url);
        }
    }

    public function testMissingBaseUrlIsIncomplete(): void
    {
        $this->assertSame('mautic.infobip.number.test.incomplete', $this->client('secret')->testConnection(new InfobipNumber())['message']);
    }

    public function testUnreachableHostGivesFixedMessageAndNeverLeaksTheKey(): void
    {
        $n   = (new InfobipNumber())->setBaseUrl('https://127.0.0.1:1');
        $res = $this->client('TOP-SECRET-KEY')->testConnection($n);

        $this->assertFalse($res['ok']);
        $this->assertNull($res['status']);
        $this->assertSame('mautic.infobip.number.test.unreachable', $res['message']);
        $this->assertStringNotContainsString('TOP-SECRET-KEY', json_encode($res));
    }

    /**
     * @return array{0: resource, 1: string, 2: string} process, base url, file where the fake Infobip logs each request path
     */
    private function fakeInfobip(int $status): array
    {
        $dir = sys_get_temp_dir().'/infobip-client-test-'.getmypid().'-'.$status;
        @mkdir($dir);
        $log = $dir.'/requests.log';
        @unlink($log);
        file_put_contents($dir.'/router.php', '<?php file_put_contents('.var_export($log, true).', $_SERVER["REQUEST_URI"]."|".($_SERVER["HTTP_AUTHORIZATION"] ?? "")."\n", FILE_APPEND); http_response_code('.$status.'); echo "{}";');

        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr((string) stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);

        $proc = proc_open(['php', '-S', '127.0.0.1:'.$port, $dir.'/router.php'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); ++$i) {
            usleep(100000);
        }

        return [$proc, 'http://127.0.0.1:'.$port, $log];
    }

    public function testForbiddenMeansTheKeyWorksButHasNoBalanceScope(): void
    {
        [$proc, $url] = $this->fakeInfobip(403);
        try {
            $res = $this->client('sms-only-key')->testConnection((new InfobipNumber())->setBaseUrl($url));
        } finally {
            proc_terminate($proc);
        }

        $this->assertTrue($res['ok']);
        $this->assertSame(403, $res['status']);
        $this->assertSame('mautic.infobip.number.test.forbidden', $res['message']);
    }

    public function testUnauthorizedStillFails(): void
    {
        [$proc, $url] = $this->fakeInfobip(401);
        try {
            $res = $this->client('wrong-key')->testConnection((new InfobipNumber())->setBaseUrl($url));
        } finally {
            proc_terminate($proc);
        }

        $this->assertFalse($res['ok']);
        $this->assertSame('mautic.infobip.number.test.unauthorized', $res['message']);
    }

    public function testBaseUrlWithEndpointPathStillHitsTheBalanceEndpointWithTheKey(): void
    {
        [$proc, $url, $log] = $this->fakeInfobip(200);
        try {
            $res = $this->client('the-key')->testConnection((new InfobipNumber())->setBaseUrl($url.'/sms/2/text/advanced'));
        } finally {
            proc_terminate($proc);
        }

        $this->assertTrue($res['ok']);
        $this->assertSame(InfobipClient::TEST_PATH.'|App the-key', trim((string) file_get_contents($log)));
    }

    /** @return iterable<string, array{?string, bool, ?string}> */
    public static function senders(): iterable
    {
        yield 'sender set' => ['SHOP', true, 'SHOP'];
        yield 'no sender' => ['', false, null];
        yield 'blank sender' => ['   ', false, null];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('senders')]
    public function testFromIsSentOnlyWhenTheNumberHasASender(string $sender, bool $hasFrom, ?string $from): void
    {
        [$proc, $url, $log] = $this->fakeInfobipBody();
        try {
            $res = $this->client('k')->sendSms((new InfobipNumber())->setBaseUrl($url)->setSender($sender), '5511988887777', 'hi');
        } finally {
            proc_terminate($proc);
        }

        $this->assertTrue($res['accepted']);
        $body = json_decode((string) file_get_contents($log), true)['messages'][0];
        $this->assertSame($hasFrom, array_key_exists('from', $body));
        $this->assertSame($from, $body['from'] ?? null);
        $this->assertSame('5511988887777', $body['destinations'][0]['to']);
    }

    /** @return array{0: resource, 1: string, 2: string} process, base url, file with the last request body */
    private function fakeInfobipBody(): array
    {
        $dir = sys_get_temp_dir().'/infobip-client-test-body-'.getmypid();
        @mkdir($dir);
        $log = $dir.'/body.json';
        @unlink($log);
        file_put_contents($dir.'/router.php', '<?php file_put_contents('.var_export($log, true).', file_get_contents("php://input")); http_response_code(200); header("Content-Type: application/json"); echo json_encode(["messages" => [["messageId" => "m1", "status" => ["groupName" => "PENDING"]]]]);');

        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr((string) stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);

        $proc = proc_open(['php', '-S', '127.0.0.1:'.$port, $dir.'/router.php'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); ++$i) {
            usleep(100000);
        }

        return [$proc, 'http://127.0.0.1:'.$port, $log];
    }
}
