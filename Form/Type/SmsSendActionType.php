<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Form\Type;

use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use MauticPlugin\MauticInfobipBundle\Model\InfobipSmsTemplateModel;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Form of the "Enviar SMS (Infobip)" campaign action: the 'status' (test only logs what would be sent, production sends, paused skips)
 * and the template to send (published ones). Only the template id is kept on the event, as 'smsTemplate'; the send loads the template
 * itself, so an edit of the template reaches every campaign that uses it.
 */
class SmsSendActionType extends AbstractType
{
    public function __construct(
        private readonly InfobipSmsTemplateModel $templateModel,
        private readonly InfobipNumberModel $numberModel,
        private readonly CorePermissions $security,
        private readonly RequestStack $requestStack,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('status', ChoiceType::class, [
            'label'      => 'mautic.infobip.campaign.sms.status',
            'label_attr' => ['class' => 'control-label'],
            'choices'    => [
                'mautic.infobip.campaign.sms.status.test'       => 'test',
                'mautic.infobip.campaign.sms.status.production' => 'production',
                'mautic.infobip.campaign.sms.status.paused'     => 'paused',
            ],
            'required'   => true,
            'attr'       => ['class' => 'form-control'],
        ]);

        $builder->add('smsTemplate', ChoiceType::class, [
            'label'       => 'mautic.infobip.campaign.sms.template',
            'label_attr'  => ['class' => 'control-label'],
            'choices'     => $this->templateChoices($this->trustedSavedId($options)),
            'placeholder' => 'mautic.infobip.campaign.sms.template.placeholder',
            'required'    => true,
            'attr'        => ['class' => 'form-control'],
            'constraints' => [new NotBlank(['message' => 'mautic.core.value.required'])],
        ]);
    }

    /**
     * The saved template id is taken only on 'edit': there the data is the event copy kept in the session. On 'new'
     * (EventController::newAction) the data is the POSTed campaignevent, so a forged smsTemplate would bypass the filter.
     *
     * @param array<string, mixed> $options
     */
    private function trustedSavedId(array $options): ?int
    {
        if ('edit' !== $this->requestStack->getCurrentRequest()?->attributes->get('objectAction')) {
            return null;
        }

        return isset($options['data']['smsTemplate']) ? (int) $options['data']['smsTemplate'] : null;
    }

    /**
     * @return array<string, int> published templates the user may view whose number the user may view too; also what validates the submitted id
     */
    private function templateChoices(?int $savedId): array
    {
        $choices = [];

        foreach ($this->templateModel->getRepository()->findBy([], ['name' => 'ASC']) as $template) {
            $number = $this->numberModel->getRepository()->find((int) $template->getInfobipNumberId());

            // The template already saved on the action stays, so editing a campaign made by someone else keeps it.
            if ($template->getId() === $savedId) {
                $choices[$template->getName().' (#'.$template->getId().')'] = (int) $template->getId();

                continue;
            }

            if (!$template->isPublished()
                || !$this->security->hasEntityAccess('infobip:smstemplates:viewown', 'infobip:smstemplates:viewother', $template->getCreatedBy())
                || null === $number || null === $number->getId()
                || !$this->security->hasEntityAccess('infobip:numbers:viewown', 'infobip:numbers:viewother', $number->getCreatedBy())) {
                continue;
            }

            $choices[$template->getName().' (#'.$template->getId().')'] = (int) $template->getId();
        }

        return $choices;
    }

    public function getBlockPrefix(): string
    {
        return 'infobip_sms_send';
    }
}
