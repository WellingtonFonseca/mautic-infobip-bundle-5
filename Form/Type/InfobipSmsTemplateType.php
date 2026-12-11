<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Form\Type;

use Mautic\CoreBundle\Form\EventListener\CleanFormSubscriber;
use Mautic\CoreBundle\Form\EventListener\FormExitSubscriber;
use Mautic\CoreBundle\Form\Type\FormButtonsType;
use Mautic\CoreBundle\Form\Type\YesNoButtonGroupType;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsTemplate;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Create/edit form of an InfobipSmsTemplate. The Router select is always there: the published Infobip numbers (plus the one already
 * saved, if it was unpublished since). 'variablesJson' is the hidden field Assets/js/sms-template.js writes the variable rows into.
 *
 * @extends AbstractType<InfobipSmsTemplate>
 */
class InfobipSmsTemplateType extends AbstractType
{
    public function __construct(
        private readonly InfobipNumberModel $numberModel,
        private readonly TranslatorInterface $translator,
        private readonly CorePermissions $security,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // The text is only ever an SMS body, and the variables field a JSON: no tag stripping on them.
        $builder->addEventSubscriber(new CleanFormSubscriber([
            'description'   => 'html',
            'text'          => 'raw',
            'variablesJson' => 'raw',
        ]));
        $builder->addEventSubscriber(new FormExitSubscriber('infobip.smstemplate', $options));

        $template = ($options['data'] ?? null) instanceof InfobipSmsTemplate ? $options['data'] : new InfobipSmsTemplate();

        $builder->add('name', TextType::class, [
            'label'      => 'mautic.core.name',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control'],
        ]);

        $builder->add('description', TextareaType::class, [
            'label'      => 'mautic.core.description',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control'],
            'required'   => false,
        ]);

        $builder->add('infobipNumberId', ChoiceType::class, [
            'label'                     => 'mautic.infobip.smstemplate.number.label',
            'label_attr'                => ['class' => 'control-label'],
            'choices'                   => $this->numberChoices(null !== $template->getId() ? $template->getInfobipNumberId() : null),
            'choice_translation_domain' => false,
            'placeholder'               => 'mautic.infobip.smstemplate.number.placeholder',
            'required'                  => true,
            'attr'                      => ['class' => 'form-control'],
            'constraints'               => [new NotBlank(['message' => 'mautic.infobip.smstemplate.error.number_required'])],
        ]);

        $builder->add('text', TextareaType::class, [
            'label'      => 'mautic.infobip.smstemplate.text',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => [
                'class'                => 'form-control',
                'rows'                 => 5,
                'onkeyup'              => 'Mautic.infobipSmsTemplateOnTextChange(this)',
                'onchange'             => 'Mautic.infobipSmsTemplateOnTextChange(this)',
                'data-onload-callback' => 'infobipSmsTemplateInit',
            ],
        ]);

        $builder->add('variablesJson', HiddenType::class, [
            'required' => false,
            'attr'     => ['class' => 'infobip-variables-json'],
        ]);

        $builder->add('isPublished', YesNoButtonGroupType::class, [
            'label' => 'mautic.core.form.available',
            'data'  => $template->isPublished(false),
        ]);

        $builder->add('buttons', FormButtonsType::class);

        if (!empty($options['action'])) {
            $builder->setAction($options['action']);
        }
    }

    /**
     * @return array<string, int> name => id of the published numbers; the saved one stays in the list, marked, so editing a template does not drop it
     */
    private function numberChoices(?int $savedId): array
    {
        $choices = [];

        foreach ($this->numberModel->getRepository()->findBy([], ['name' => 'ASC']) as $number) {
            // Only numbers the user may view: the choice list is also what validates the submitted id.
            if ($number->getId() !== $savedId
                && !$this->security->hasEntityAccess('infobip:numbers:viewown', 'infobip:numbers:viewother', $number->getCreatedBy())) {
                continue;
            }

            if ($number->isPublished()) {
                $choices[(string) $number->getName().('' !== trim((string) $number->getSender()) ? ' ('.$number->getSender().')' : '')] = (int) $number->getId();
            } elseif ($number->getId() === $savedId) {
                $choices[$this->translator->trans('mautic.infobip.smstemplate.number.inactive', ['%name%' => (string) $number->getName()])] = (int) $number->getId();
            }
        }

        return $choices;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => InfobipSmsTemplate::class]);
    }

    public function getBlockPrefix(): string
    {
        return 'infobip_sms_template';
    }
}
