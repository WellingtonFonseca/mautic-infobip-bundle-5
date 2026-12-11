<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Service;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsSend;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use MauticPlugin\MauticInfobipBundle\Service\InfobipClient;
use MauticPlugin\MauticInfobipBundle\Service\InfobipSmsSender;
use MauticPlugin\MauticInfobipBundle\Service\SmsStatusNotifier;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\RouterInterface;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class InfobipSendBodiesTest extends TestCase
{
    private const TOKEN = 'tok3n-secret-0123456789abcdef';

    /** infobip-send-bodies · token masked: the kept request never carries the report token nor the API key. */
    public function testKeptRequestHasTheMessageButNeitherTokenNorKey(): void
    {
        [$proc, $url] = $this->fakeInfobip();
        try {
            $res = $this->client()->sendSms($this->number($url), '5511988887777', 'hello', 'ibs:5');
        } finally {
            proc_terminate($proc);
        }

        $this->assertTrue($res['accepted']);
        $kept = json_decode($res['request'], true);
        $this->assertSame('5511988887777', $kept['messages'][0]['destinations'][0]['to']);
        $this->assertSame('hello', $kept['messages'][0]['text']);
        $this->assertSame('ibs:5', $kept['messages'][0]['callbackData']);
        $this->assertStringContainsString('/sms/report/3/***', $kept['messages'][0]['notifyUrl']);
        $this->assertStringNotContainsString(self::TOKEN, $res['request']);
        $this->assertStringNotContainsString('API-KEY-XYZ', $res['request']);
        $this->assertStringContainsString('m1', $res['response']);
    }

    /** infobip-send-bodies · unreachable: the request is still kept so the modal shows what was tried. */
    public function testUnreachableHostStillKeepsTheRequest(): void
    {
        $res = $this->client()->sendSms($this->number('http://127.0.0.1:1'), '5511988887777', 'hello');

        $this->assertFalse($res['accepted']);
        $this->assertSame('', $res['response']);
        $this->assertStringContainsString('hello', $res['request']);
        $this->assertStringNotContainsString(self::TOKEN, $res['request']);
    }

    /** infobip-send-bodies · sender persists: both bodies reach the send row. */
    public function testSenderStoresRequestAndResponseOnTheRow(): void
    {
        $persisted = [];
        $em        = $this->createMock(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(function (InfobipSmsSend $s) use (&$persisted): void {
            $persisted[] = $s;
        });
        $client = $this->createMock(InfobipClient::class);
        $client->method('sendSms')->willReturn(['accepted' => false, 'status' => 400, 'messageId' => null, 'error' => 'bad', 'response' => '{"e":1}', 'code' => 'X', 'request' => '{"messages":[]}']);

        (new InfobipSmsSender($em, $client, $this->createMock(SmsStatusNotifier::class)))->send($this->createMock(InfobipNumber::class), 7, '5511', 'oi');

        $row = $persisted[0];
        $this->assertSame('{"messages":[]}', $row->getRequestBody());
        $this->assertSame('{"e":1}', $row->getResponseBody());
    }

    /** infobip-send-bodies · no request: a client answer without request leaves the body empty (null), not a crash. */
    public function testAnswerWithoutRequestLeavesRequestBodyNull(): void
    {
        $persisted = [];
        $em        = $this->createMock(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(function (InfobipSmsSend $s) use (&$persisted): void {
            $persisted[] = $s;
        });
        $client = $this->createMock(InfobipClient::class);
        $client->method('sendSms')->willReturn(['accepted' => false, 'status' => null, 'messageId' => null, 'error' => 'send not enabled', 'response' => '', 'code' => null]);

        (new InfobipSmsSender($em, $client, $this->createMock(SmsStatusNotifier::class)))->send($this->createMock(InfobipNumber::class), 7, '5511', 'oi');

        $this->assertNull($persisted[0]->getRequestBody());
        $this->assertNull($persisted[0]->getResponseBody());
    }

    private function client(): InfobipClient
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->method('decryptApiKey')->willReturn('API-KEY-XYZ');
        $core = $this->createMock(CoreParametersHelper::class);
        $core->method('get')->willReturn('https://mautic.example.com');
        $router = $this->createMock(RouterInterface::class);
        $router->method('generate')->willReturnCallback(static fn (string $r, array $p): string => '/sms/report/'.$p['numberId'].'/'.$p['token']);

        return new InfobipClient($model, $core, $router, static fn (string $h): bool => true);
    }

    private function number(string $url): InfobipNumber
    {
        $n = (new InfobipNumber())->setBaseUrl($url);
        (new \ReflectionProperty(InfobipNumber::class, 'reportToken'))->setValue($n, self::TOKEN);
        (new \ReflectionProperty(InfobipNumber::class, 'id'))->setValue($n, 3);

        return $n;
    }

    /** @return array{0: resource, 1: string} */
    private function fakeInfobip(): array
    {
        $dir = sys_get_temp_dir().'/infobip-send-bodies-'.getmypid();
        @mkdir($dir);
        file_put_contents($dir.'/router.php', '<?php http_response_code(200); header("Content-Type: application/json"); echo json_encode(["messages" => [["messageId" => "m1", "status" => ["groupName" => "PENDING"]]]]);');
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr((string) stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);
        $proc = proc_open(['php', '-S', '127.0.0.1:'.$port, $dir.'/router.php'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); ++$i) {
            usleep(100000);
        }

        return [$proc, 'http://127.0.0.1:'.$port];
    }
}
