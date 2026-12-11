<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Service;

use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use MauticPlugin\MauticInfobipBundle\Service\InfobipClient;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** infobip-permission-checklist: what "Test connection" saves about the scopes of the key. */
#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class InfobipPermissionChecklistTest extends TestCase
{
    private function client(string $key): InfobipClient
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->method('decryptApiKey')->willReturn($key);

        return new InfobipClient($model, null, null, static fn (string $h): bool => true);
    }

    /**
     * @param array<string, int> $statusByPrefix request path prefix => status (default 200)
     *
     * @return array{0: resource, 1: string, 2: string}
     */
    private function fake(string $case, array $statusByPrefix): array
    {
        $dir = sys_get_temp_dir().'/infobip-permission-checklist-'.getmypid().'-'.md5($case);
        @mkdir($dir);
        $log = $dir.'/requests.log';
        @unlink($log);
        file_put_contents($dir.'/router.php', '<?php $m = '.var_export($statusByPrefix, true).'; $p = $_SERVER["REQUEST_URI"]; '
            .'file_put_contents('.var_export($log, true).', $_SERVER["REQUEST_METHOD"]." ".$p."\n", FILE_APPEND); '
            .'$s = 200; foreach ($m as $k => $v) { if (str_starts_with($p, $k)) { $s = $v; } } http_response_code($s); echo "{}";');

        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr((string) stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);
        $proc = proc_open(['php', '-S', '127.0.0.1:'.$port, $dir.'/router.php'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); ++$i) {
            usleep(100000);
        }

        return [$proc, 'http://127.0.0.1:'.$port, $log];
    }

    /** @param array<string, int> $map */
    private function check(string $case, array $map): array
    {
        [$proc, $url, $log] = $this->fake($case, $map);
        try {
            $res = $this->client('the-key')->checkPermissions((new InfobipNumber())->setBaseUrl($url));
        } finally {
            proc_terminate($proc);
        }

        return $res + ['log' => is_file($log) ? trim((string) file_get_contents($log)) : ''];
    }

    public function testFullKeyPassesEverythingAndFailsNothing(): void
    {
        $r = $this->check('full key', ['/sms/2' => 400]);

        $this->assertNull($r['error']);
        $this->assertSame([], $r['failed']);
        $this->assertSame(
            ['mautic.infobip.number.perm.send', 'mautic.infobip.number.perm.logs', 'mautic.infobip.number.perm.reports', 'mautic.infobip.number.perm.balance'],
            $r['passed']
        );
        $this->assertSame(['send' => true, 'logs' => true, 'reports' => true, 'balance' => true], $r['flags']);
    }

    public function testScopeWithoutAccessGoesToFailedAndFlagFalseOthersStayPassed(): void
    {
        $r = $this->check('balance forbidden', ['/sms/2' => 400, '/account/1/balance' => 403]);

        $this->assertNull($r['error']);
        $this->assertSame(['mautic.infobip.number.perm.balance.missing_optional'], $r['failed']);
        $this->assertFalse($r['flags']['balance']);
        $this->assertTrue($r['flags']['send']);
        $this->assertContains('mautic.infobip.number.perm.logs', $r['passed']);
    }

    public function testSendForbiddenBlocksSendOnly(): void
    {
        $r = $this->check('send forbidden', ['/sms/2' => 403]);

        $this->assertSame(['mautic.infobip.number.perm.send.missing'], $r['failed']);
        $this->assertFalse($r['flags']['send']);
        $this->assertTrue($r['flags']['logs']);
    }

    public function testUnexpectedStatusIsUnverifiedAndLeavesNoFlag(): void
    {
        $r = $this->check('server error', ['/sms/2' => 400, '/account/1/balance' => 500]);

        $this->assertSame(['mautic.infobip.number.perm.balance.unverified'], $r['failed']);
        $this->assertArrayNotHasKey('balance', $r['flags']);
    }

    public function testRefusedKeyStopsTheCheckWithNoChecklist(): void
    {
        $r = $this->check('key refused', ['/sms' => 401]);

        $this->assertSame('mautic.infobip.number.test.unauthorized', $r['error']);
        $this->assertSame([], $r['passed']);
        $this->assertSame([], $r['failed']);
        $this->assertSame([], $r['flags']);
    }

    public function testProbesNeverSendOrConsumeAnything(): void
    {
        $r = $this->check('read only probes', ['/sms/2' => 400]);

        foreach (explode("\n", $r['log']) as $line) {
            $this->assertStringNotContainsString('/sms/1/', $line, 'reports/inbox endpoints consume data');
        }
        $this->assertStringContainsString('POST /sms/2/text/advanced', $r['log']);
        $this->assertStringContainsString('GET /sms/3/logs?limit=1', $r['log']);
        $this->assertStringContainsString('GET /account/1/balance', $r['log']);
    }

    public function testUnreachableHostIsAnErrorAndNeverLeaksTheKey(): void
    {
        $r = $this->client('TOP-SECRET-KEY')->checkPermissions((new InfobipNumber())->setBaseUrl('https://127.0.0.1:1'));

        $this->assertSame('mautic.infobip.number.test.unreachable', $r['error']);
        $this->assertSame([], $r['flags']);
        $this->assertStringNotContainsString('TOP-SECRET-KEY', json_encode($r));
    }

    public function testMissingKeyIsIncomplete(): void
    {
        $r = $this->client('')->checkPermissions((new InfobipNumber())->setBaseUrl('https://xyz.api.infobip.com'));

        $this->assertSame('mautic.infobip.number.test.incomplete', $r['error']);
    }

    public function testSendIsBlockedWithoutCallingInfobipOnlyWhenTheTestSawItMissing(): void
    {
        $never = (new InfobipNumber())->setBaseUrl('https://127.0.0.1:1')->setSender('x');
        $this->assertTrue($never->isAllowed('send'), 'never tested keeps working');

        $blocked = (new InfobipNumber())->setBaseUrl('https://127.0.0.1:1')->setSender('x')->setPermissions(['send' => false]);
        $this->assertFalse($blocked->isAllowed('send'));
        $this->assertTrue($blocked->isAllowed('logs'), 'an ability the test did not see is not blocked');
        $this->assertNull($blocked->permissionFlag('logs'));

        $sent = $this->client('k')->sendSms($blocked, '+5511999999999', 'hi');
        $this->assertFalse($sent['accepted']);
        $this->assertNull($sent['status'], 'no call to Infobip was made');
        $this->assertStringContainsString('send not enabled', $sent['error']);
    }

    public function testPermissionsRoundTripKeepsOnlyKnownAbilitiesAsBooleans(): void
    {
        $n = (new InfobipNumber())->setPermissions(['send' => true, 'logs' => false, 'evil' => true]);

        $this->assertSame(['send' => true, 'logs' => false], $n->getPermissions());
        $this->assertSame([], $n->setPermissions([])->getPermissions());
    }
}
