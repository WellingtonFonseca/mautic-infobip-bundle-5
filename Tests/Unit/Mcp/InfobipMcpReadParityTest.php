<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsTemplate;
use MauticPlugin\MauticInfobipBundle\Mcp\GetNumberTool;
use MauticPlugin\MauticInfobipBundle\Mcp\GetSmsTemplateTool;
use MauticPlugin\MauticInfobipBundle\Mcp\ListNumbersTool;
use MauticPlugin\MauticInfobipBundle\Mcp\ListSmsSendFilterOptionsTool;
use MauticPlugin\MauticInfobipBundle\Mcp\ListSmsSendsTool;
use MauticPlugin\MauticInfobipBundle\Mcp\ListSmsTemplatesTool;
use MauticPlugin\MauticInfobipBundle\Service\SendFilters;
use MauticPlugin\MauticInfobipBundle\Service\SendListReader;
use MauticPlugin\MauticInfobipBundle\Service\SmsTemplateUsageFinder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * MAU-86: read tools (get number/template, list with filters + paging, sends list + filter options) and the infobip-send-sms recipe.
 */
#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class InfobipMcpReadParityTest extends TestCase
{
    private const SECRET = 'SECRET-API-KEY-123';
    private const TOKEN  = 'SECRET-TOKEN-456';

    /** @param list<string> $denied permission keys (first argument of hasEntityAccess / isGranted) the user lacks */
    private function controller(array $denied = []): InfobipApiController
    {
        $security = $this->createMock(CorePermissions::class);
        $security->method('isGranted')->willReturnCallback(static fn ($p) => !in_array($p, $denied, true));
        $security->method('hasEntityAccess')->willReturnCallback(static fn ($own) => !in_array($own, $denied, true));
        $c = (new \ReflectionClass(InfobipApiController::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(CommonController::class, 'security'))->setValue($c, $security);

        return $c;
    }

    private function number(int $id, string $name, bool $published = true): InfobipNumber
    {
        $n = (new InfobipNumber())->setName($name)->setSender('S'.$id)->setApiKey(self::SECRET);
        $n->setIsPublished($published);
        (new \ReflectionProperty($n, 'id'))->setValue($n, $id);
        (new \ReflectionProperty(InfobipNumber::class, 'reportToken'))->setValue($n, self::TOKEN);

        return $n;
    }

    private function template(int $id, string $name, int $numberId, bool $published = true, string $text = 'hello'): InfobipSmsTemplate
    {
        $t = (new InfobipSmsTemplate())->setName($name)->setInfobipNumberId($numberId)->setText($text);
        $t->setIsPublished($published);
        (new \ReflectionProperty($t, 'id'))->setValue($t, $id);

        return $t;
    }

    /** @param list<object> $numbers @param list<object> $templates */
    private function em(array $numbers = [], array $templates = []): EntityManagerInterface
    {
        $numberRepo = $this->createMock(EntityRepository::class);
        $numberRepo->method('findBy')->willReturn($numbers);
        $numberRepo->method('findAll')->willReturn($numbers);
        $numberRepo->method('find')->willReturnCallback(static function (int $id) use ($numbers) {
            foreach ($numbers as $n) {
                if ($n->getId() === $id) {
                    return $n;
                }
            }

            return null;
        });
        $templateRepo = $this->createMock(EntityRepository::class);
        $templateRepo->method('findBy')->willReturn($templates);
        $templateRepo->method('findAll')->willReturn($templates);
        $templateRepo->method('find')->willReturnCallback(static function (int $id) use ($templates) {
            foreach ($templates as $t) {
                if ($t->getId() === $id) {
                    return $t;
                }
            }

            return null;
        });
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(static fn (string $class) => InfobipNumber::class === $class ? $numberRepo : $templateRepo);

        return $em;
    }

    private function many(): array
    {
        $numbers = [];
        for ($i = 1; $i <= 5; ++$i) {
            $numbers[] = $this->number($i, sprintf('read-parity · number %d', $i), 0 !== $i % 2);
        }

        return $numbers;
    }

    // ---- get number

    public function testGetNumberNeverLeaksKeyOrTokenAndMasksWebhookUrls(): void
    {
        $router = $this->createMock(RouterInterface::class);
        $router->method('generate')->willReturnCallback(static fn (string $r, array $p) => 'https://m.test/'.$r.'/'.$p['numberId'].'/'.rawurlencode($p['token']));
        $tool = new GetNumberTool($this->controller(), $this->em([$this->number(7, 'read-parity · get number')]), $router);
        $r    = $tool->call(['id' => 7]);
        $this->assertFalse($r['isError']);
        $n = $r['structuredContent']['number'];
        $this->assertSame(7, $n['id']);
        $this->assertTrue($n['hasApiKey']);
        $this->assertTrue($n['canEdit']);
        $this->assertStringContainsString('********', $n['reportUrl']);
        $this->assertStringContainsString('/7/', $n['inboundUrl']);
        $whole = json_encode($r);
        $this->assertStringNotContainsString(self::SECRET, $whole);
        $this->assertStringNotContainsString(self::TOKEN, $whole);
        $this->assertArrayNotHasKey('apiKey', $n);
    }

    public function testGetNumberUnknownHiddenAndBadArgsAreErrors(): void
    {
        $router = $this->createMock(RouterInterface::class);
        $em     = $this->em([$this->number(7, 'read-parity · get number')]);
        $this->assertTrue((new GetNumberTool($this->controller(), $em, $router))->call(['id' => 999])['isError']);
        $this->assertTrue((new GetNumberTool($this->controller(['infobip:numbers:viewown']), $em, $router))->call(['id' => 7])['isError'], 'no view permission looks like not found');
        foreach ([[], ['id' => 0], ['id' => '7'], ['id' => 7, 'x' => 1]] as $args) {
            $this->assertTrue((new GetNumberTool($this->controller(), $em, $router))->call($args)['isError'], json_encode($args));
        }
    }

    // ---- get template

    public function testGetTemplateReturnsVariablesNumberNameAndHidesCampaignUsagesWithoutPermission(): void
    {
        $usages = $this->createMock(SmsTemplateUsageFinder::class);
        $usages->method('findUsages')->willReturn([['id' => 3, 'name' => 'camp']]);
        $em = $this->em([$this->number(4, 'read-parity · tpl number')], [$this->template(11, 'read-parity · tpl', 4, true, 'Hi {{name}}')]);

        $r = (new GetSmsTemplateTool($this->controller(), $em, $usages))->call(['id' => 11]);
        $this->assertFalse($r['isError']);
        $t = $r['structuredContent']['template'];
        $this->assertSame('read-parity · tpl number', $t['numberName']);
        $this->assertSame([['id' => 3, 'name' => 'camp']], $t['campaignUsages']);

        $noCampaigns = (new GetSmsTemplateTool($this->controller(['campaign:campaigns:viewother']), $em, $usages))->call(['id' => 11]);
        $this->assertNull($noCampaigns['structuredContent']['template']['campaignUsages'], 'null (unknown), not [] (none)');

        $this->assertTrue((new GetSmsTemplateTool($this->controller(), $em, $usages))->call(['id' => 12])['isError']);
        $this->assertTrue((new GetSmsTemplateTool($this->controller(['infobip:smstemplates:viewown']), $em, $usages))->call(['id' => 11])['isError']);
        $this->assertTrue((new GetSmsTemplateTool($this->controller(), $em, $usages))->call([])['isError']);
    }

    // ---- list numbers

    public function testListNumbersPagesWithoutLosingOrDuplicatingRows(): void
    {
        $tool = new ListNumbersTool($this->controller(), $this->em($this->many()));
        $seen = [];
        foreach ([1, 2, 3] as $page) {
            $r = $tool->call(['limit' => 2, 'page' => $page]);
            $this->assertFalse($r['isError']);
            $this->assertSame(5, $r['structuredContent']['total']);
            $this->assertSame($page, $r['structuredContent']['page']);
            $this->assertSame(2, $r['structuredContent']['limit']);
            foreach ($r['structuredContent']['numbers'] as $row) {
                $seen[] = $row['id'];
            }
        }
        $this->assertSame([1, 2, 3, 4, 5], $seen);
        $this->assertSame([], $tool->call(['limit' => 2, 'page' => 4])['structuredContent']['numbers']);
    }

    public function testListNumbersFiltersSearchPublishedAndOrder(): void
    {
        $tool = new ListNumbersTool($this->controller(), $this->em($this->many()));
        $pub  = $tool->call(['published' => 1])['structuredContent'];
        $this->assertSame(3, $pub['total']);
        $this->assertSame([1, 3, 5], array_column($pub['numbers'], 'id'));
        $this->assertSame(2, $tool->call(['published' => 0])['structuredContent']['total']);
        $this->assertSame([3], array_column($tool->call(['search' => 'NUMBER 3'])['structuredContent']['numbers'], 'id'), 'search is case-insensitive');
        $this->assertSame([5, 4, 3, 2, 1], array_column($tool->call(['orderBy' => 'id', 'orderByDir' => 'desc'])['structuredContent']['numbers'], 'id'));
        $json = json_encode($tool->call([]));
        $this->assertStringNotContainsString(self::SECRET, $json);
    }

    public function testListNumbersOnlyReturnsWhatTheUserMayViewAndRejectsBadArgs(): void
    {
        $this->assertSame(0, (new ListNumbersTool($this->controller(['infobip:numbers:viewown']), $this->em($this->many())))->call([])['structuredContent']['total']);
        $tool = new ListNumbersTool($this->controller(), $this->em($this->many()));
        foreach ([['limit' => 101], ['limit' => 0], ['page' => 0], ['published' => 2], ['published' => '1'], ['orderByDir' => 'up'], ['search' => 5], ['orderBy' => 3]] as $args) {
            $this->assertTrue($tool->call($args)['isError'], json_encode($args));
        }
    }

    // ---- list templates

    public function testListTemplatesFiltersByNumberPublishedSearchAndPages(): void
    {
        $tpls = [
            $this->template(1, 'read-parity · a', 4, true, 'alpha'),
            $this->template(2, 'read-parity · b', 4, false, 'beta'),
            $this->template(3, 'read-parity · c', 5, true, 'gamma'),
            $this->template(4, 'read-parity · d', 4, true, 'delta'),
        ];
        $tool = new ListSmsTemplatesTool($this->controller(), $this->em([], $tpls));
        $r    = $tool->call(['numberId' => 4, 'published' => 1, 'limit' => 1, 'page' => 2])['structuredContent'];
        $this->assertSame(2, $r['total']);
        $this->assertSame([4], array_column($r['templates'], 'id'));
        $this->assertSame([3], array_column($tool->call(['search' => 'GAMMA'])['structuredContent']['templates'], 'id'), 'search also reads the text');
        $this->assertSame(4, $tool->call([])['structuredContent']['total']);
        $this->assertSame(0, (new ListSmsTemplatesTool($this->controller(['infobip:smstemplates:viewown']), $this->em([], $tpls)))->call([])['structuredContent']['total']);
        foreach ([['numberId' => 0], ['limit' => 101], ['published' => 3], ['orderByDir' => 'x']] as $args) {
            $this->assertTrue($tool->call($args)['isError'], json_encode($args));
        }
    }

    // ---- sends list + filter options

    private function filters(): SendFilters
    {
        $params = $this->createMock(CoreParametersHelper::class);
        $params->method('get')->willReturn('America/Sao_Paulo');
        $tr = $this->createMock(TestTranslator::class);
        $tr->method('getLocale')->willReturn('en');

        return new SendFilters($params, $tr);
    }

    public function testListSendsPassesFiltersAndPagingToTheReader(): void
    {
        $reader = $this->createMock(SendListReader::class);
        $got    = [];
        $reader->method('search')->willReturnCallback(function (array $f, int $page, int $limit) use (&$got) {
            $got = [$f, $page, $limit];

            return ['total' => 41, 'items' => [['id' => 1]]];
        });
        $tool = new ListSmsSendsTool($this->controller(), $reader, $this->filters());
        $r    = $tool->call(['campaign' => 2, 'template' => 3, 'number' => 4, 'source' => 'campaign', 'status' => 'failed', 'search' => 'x', 'from' => '2026-01-02', 'to' => '2026-01-03', 'page' => 3, 'limit' => 10]);
        $this->assertFalse($r['isError']);
        $this->assertSame(41, $r['structuredContent']['total']);
        $this->assertSame(3, $r['structuredContent']['page']);
        $this->assertSame(10, $r['structuredContent']['limit']);
        [$f, $page, $limit] = $got;
        $this->assertSame([3, 10], [$page, $limit]);
        $this->assertSame([2, 3, 4, 'campaign', 'failed', 'x'], [$f['campaign'], $f['template'], $f['number'], $f['source'], $f['status'], $f['search']]);
        $this->assertSame('2026-01-02', $f['from']->format('Y-m-d'));
        $this->assertSame('2026-01-04', $f['to']->format('Y-m-d'), 'to is inclusive: the filter ends at the start of the next day');

        $tool->call([]);
        $this->assertSame([[], 1, 30], $got);
    }

    public function testListSendsRejectsBadFiltersAndNeedsPermissionBeforeReading(): void
    {
        $reader = $this->createMock(SendListReader::class);
        $reader->expects($this->never())->method('search');
        $tool = new ListSmsSendsTool($this->controller(), $reader, $this->filters());
        foreach ([['status' => 'bogus'], ['from' => '02/01/2026'], ['to' => 'nope'], ['limit' => 101], ['page' => 0], ['campaign' => 0], ['source' => 3], ['origin' => 'bogus'], ['bogus' => 1]] as $args) {
            $this->assertTrue($tool->call($args)['isError'], json_encode($args));
        }
        $denied = (new ListSmsSendsTool($this->controller(['infobip:sends:viewother']), $reader, $this->filters()))->call([]);
        $this->assertTrue($denied['isError']);
        $this->assertStringContainsString('Access denied', $denied['content'][0]['text']);
    }

    public function testFilterOptionsListOnlyViewableNumbersAndTemplatesAndAllStatuses(): void
    {
        $reader = $this->createMock(SendListReader::class);
        $reader->method('filterOptions')->willReturn(['campaigns' => [2 => 'camp'], 'sources' => ['campaign' => 'Campaign'], 'origins' => ['campaign' => 'Campaign', 'segment' => 'Segment']]);
        $em   = $this->em([$this->number(2, 'read-parity · b'), $this->number(1, 'read-parity · a')], [$this->template(9, 'read-parity · t', 1)]);
        $r    = (new ListSmsSendFilterOptionsTool($this->controller(), $reader, $em))->call([]);
        $this->assertFalse($r['isError']);
        $o = $r['structuredContent'];
        $this->assertSame([1, 2], array_column($o['numbers'], 'id'), 'sorted by name');
        $this->assertSame([['id' => 9, 'name' => 'read-parity · t']], $o['templates']);
        $this->assertSame([['id' => 2, 'name' => 'camp']], $o['campaigns']);
        $this->assertSame([['id' => 'campaign', 'name' => 'Campaign']], $o['sources']);
        $this->assertSame([['id' => 'campaign', 'name' => 'Campaign'], ['id' => 'segment', 'name' => 'Segment']], $o['origins']);
        $this->assertSame(SendListReader::STATUSES, $o['statuses']);

        $hidden = (new ListSmsSendFilterOptionsTool($this->controller(['infobip:numbers:viewown', 'infobip:smstemplates:viewown']), $reader, $em))->call([])['structuredContent'];
        $this->assertSame([], $hidden['numbers']);
        $this->assertSame([], $hidden['templates']);

        $this->assertTrue((new ListSmsSendFilterOptionsTool($this->controller(['infobip:sends:viewother']), $reader, $em))->call([])['isError']);
        $this->assertTrue((new ListSmsSendFilterOptionsTool($this->controller(), $reader, $em))->call(['x' => 1])['isError']);
    }

    // ---- recipe: the calls it tells the AI to make must be accepted by the tools

    public function testSendSmsRecipeCallsAreAcceptedByTheTools(): void
    {
        $md = (string) file_get_contents(__DIR__.'/../../../Mcp/Recipes/infobip-send-sms.md');
        $this->assertSame(1, preg_match('/`infobip_list_numbers` with `(\{[^`]+\})`/', $md, $a), 'recipe step 1 passes filters');
        $this->assertSame(1, preg_match('/`infobip_list_sms_templates` with `(\{[^`]+\})`/', $md, $b), 'recipe step 2 passes filters');
        $numbersArgs   = json_decode($a[1], true, 512, JSON_THROW_ON_ERROR);
        $templatesArgs = json_decode(str_replace('<id>', '4', $b[1]), true, 512, JSON_THROW_ON_ERROR);

        $numbers = $this->many();
        for ($i = 6; $i <= 130; ++$i) {
            $numbers[] = $this->number($i, sprintf('read-parity · number %d', $i), true);
        }
        $tools = new ListNumbersTool($this->controller(), $this->em($numbers));
        $r     = $tools->call($numbersArgs);
        $this->assertFalse($r['isError'], 'recipe arguments are valid');
        $total = $r['structuredContent']['total'];
        $limit = $r['structuredContent']['limit'];
        $this->assertSame(128, $total, 'published only');
        $this->assertGreaterThan($limit, $total, 'more than one page, so the recipe loop is needed');
        $ids = array_column($r['structuredContent']['numbers'], 'id');
        for ($page = 2; ($page - 1) * $limit < $total; ++$page) {
            $ids = array_merge($ids, array_column($tools->call($numbersArgs + ['page' => $page])['structuredContent']['numbers'], 'id'));
        }
        $this->assertCount(128, array_unique($ids), 'following page+1 while page*limit<total reaches every published number');
        $this->assertStringContainsString('page * limit < total', $md);

        $tpl = new ListSmsTemplatesTool($this->controller(), $this->em([], [$this->template(1, 'read-parity · t1', 4), $this->template(2, 'read-parity · t2', 4, false), $this->template(3, 'read-parity · t3', 5)]));
        $t   = $tpl->call($templatesArgs);
        $this->assertFalse($t['isError']);
        $this->assertSame([1], array_column($t['structuredContent']['templates'], 'id'), 'only published templates of the chosen number');
    }
}


interface TestTranslator extends TranslatorInterface, LocaleAwareInterface
{
}
