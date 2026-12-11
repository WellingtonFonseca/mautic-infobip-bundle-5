<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Form;

use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumberRepository;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsTemplate;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsTemplateRepository;
use MauticPlugin\MauticInfobipBundle\Form\Type\InfobipSmsTemplateType;
use MauticPlugin\MauticInfobipBundle\Form\Type\SmsSendActionType;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use MauticPlugin\MauticInfobipBundle\Model\InfobipSmsTemplateModel;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Translation\TranslatorInterface;

/** MED-2 / MED-3: the number picker and the campaign template picker list only what the user may view. */
#[Group('area:plugin-settings')]
#[Group('risk:CRITICO')]
class InfobipPickersPerOwnerTest extends TestCase
{
    private const MINE   = 7;
    private const OTHERS = 8;

    /** infobip-pickers-per-owner · template form: a number of another owner is not offered (viewown only). */
    public function testTemplateFormListsOnlyViewableNumbers(): void
    {
        $choices = $this->numberPicker(new InfobipSmsTemplate(), viewOther: false);

        $this->assertSame([1], array_values($choices));
    }

    /** infobip-pickers-per-owner · template form: viewother sees all published numbers. */
    public function testTemplateFormViewOtherSeesAll(): void
    {
        $this->assertEqualsCanonicalizing([1, 2], array_values($this->numberPicker(new InfobipSmsTemplate(), viewOther: true)));
    }

    /** infobip-pickers-per-owner · template form: a forged id of a hidden number is not among the valid choices (new template). */
    public function testTemplateFormNewTemplateIgnoresForgedNumberId(): void
    {
        $forged = new InfobipSmsTemplate();
        $forged->setInfobipNumberId(2);

        $this->assertNotContains(2, $this->numberPicker($forged, viewOther: false));
    }

    /** infobip-pickers-per-owner · campaign action: templates of another owner / of a hidden number are not offered. */
    public function testCampaignActionListsOnlyViewableTemplates(): void
    {
        $choices = $this->actionPicker(viewOther: false, action: 'new', savedTemplate: null);

        $this->assertSame([10], array_values($choices));
    }

    /** infobip-pickers-per-owner · campaign action edit: the template already saved on the event stays pickable. */
    public function testCampaignActionEditKeepsSavedTemplate(): void
    {
        $choices = $this->actionPicker(viewOther: false, action: 'edit', savedTemplate: 11);

        $this->assertEqualsCanonicalizing([10, 11], array_values($choices));
    }

    /** infobip-pickers-per-owner · campaign action new: a forged smsTemplate in the POST does not unlock a hidden template. */
    public function testCampaignActionNewIgnoresForgedTemplate(): void
    {
        $choices = $this->actionPicker(viewOther: false, action: 'new', savedTemplate: 11);

        $this->assertNotContains(11, $choices);
    }

    /** @return array<string, int> */
    private function numberPicker(InfobipSmsTemplate $data, bool $viewOther): array
    {
        $numbers = $this->numberModel([1 => self::MINE, 2 => self::OTHERS]);
        $type    = new InfobipSmsTemplateType($numbers, $this->createMock(TranslatorInterface::class), $this->security($viewOther));

        return $this->captured(fn (FormBuilderInterface $b) => $type->buildForm($b, ['data' => $data, 'action' => '', 'objectAction' => 'new']), 'infobipNumberId');
    }

    /** @return array<string, int> */
    private function actionPicker(bool $viewOther, string $action, ?int $savedTemplate): array
    {
        $numbers = $this->numberModel([1 => self::MINE, 2 => self::OTHERS]);
        $repo    = $this->createMock(InfobipSmsTemplateRepository::class);
        $repo->method('findBy')->willReturn([
            $this->template(10, 1, self::MINE),    // mine, number mine
            $this->template(11, 2, self::OTHERS),  // other owner
            $this->template(12, 2, self::MINE),    // mine, but its number is of another owner
        ]);
        $templates = $this->createMock(InfobipSmsTemplateModel::class);
        $templates->method('getRepository')->willReturn($repo);
        $stack = new RequestStack();
        $stack->push(new Request([], [], ['objectAction' => $action]));
        $type = new SmsSendActionType($templates, $numbers, $this->security($viewOther), $stack);

        return $this->captured(fn (FormBuilderInterface $b) => $type->buildForm($b, ['data' => null === $savedTemplate ? [] : ['smsTemplate' => $savedTemplate]]), 'smsTemplate');
    }

    private function template(int $id, int $numberId, int $owner): InfobipSmsTemplate
    {
        $t = $this->createMock(InfobipSmsTemplate::class);
        $t->method('getId')->willReturn($id);
        $t->method('getName')->willReturn('t'.$id);
        $t->method('isPublished')->willReturn(true);
        $t->method('getInfobipNumberId')->willReturn($numberId);
        $t->method('getCreatedBy')->willReturn($owner);

        return $t;
    }

    /** @param array<int, int> $owners number id => owner */
    private function numberModel(array $owners): InfobipNumberModel
    {
        $list = [];
        foreach ($owners as $id => $owner) {
            $n = $this->createMock(InfobipNumber::class);
            $n->method('getId')->willReturn($id);
            $n->method('getName')->willReturn('n'.$id);
            $n->method('getSender')->willReturn('');
            $n->method('isPublished')->willReturn(true);
            $n->method('getCreatedBy')->willReturn($owner);
            $list[$id] = $n;
        }
        $repo = $this->createMock(InfobipNumberRepository::class);
        $repo->method('findBy')->willReturn(array_values($list));
        $repo->method('find')->willReturnCallback(fn ($id) => $list[$id] ?? null);
        $model = $this->createMock(InfobipNumberModel::class);
        $model->method('getRepository')->willReturn($repo);

        return $model;
    }

    /** Current user owns self::MINE: viewown passes for it, viewother only when granted. */
    private function security(bool $viewOther): CorePermissions
    {
        $sec = $this->createMock(CorePermissions::class);
        $sec->method('hasEntityAccess')->willReturnCallback(fn ($own, $other, $owner) => self::MINE === $owner || $viewOther);

        return $sec;
    }

    /** @return array<string, int> */
    private function captured(callable $build, string $field): array
    {
        $found   = [];
        $builder = $this->createMock(FormBuilderInterface::class);
        $builder->method('add')->willReturnCallback(function ($name, $type = null, array $opts = []) use ($field, &$found, $builder) {
            if ($name === $field) {
                $found = $opts['choices'];
            }

            return $builder;
        });
        $builder->method('addEventSubscriber')->willReturn($builder);
        $build($builder);

        return $found;
    }
}
