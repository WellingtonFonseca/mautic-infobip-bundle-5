<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Form\Type;

use MauticPlugin\MauticInfobipBundle\Model\InfobipSmsTemplateModel;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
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
            'choices'     => $this->templateModel->getRepository()->getPublishedChoices(),
            'placeholder' => 'mautic.infobip.campaign.sms.template.placeholder',
            'required'    => true,
            'attr'        => ['class' => 'form-control'],
            'constraints' => [new NotBlank(['message' => 'mautic.core.value.required'])],
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'infobip_sms_send';
    }
}
