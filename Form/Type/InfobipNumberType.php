<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Form\Type;

use Mautic\CoreBundle\Form\EventListener\CleanFormSubscriber;
use Mautic\CoreBundle\Form\EventListener\FormExitSubscriber;
use Mautic\CoreBundle\Form\Type\FormButtonsType;
use Mautic\CoreBundle\Form\Type\YesNoButtonGroupType;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Create/edit form of an InfobipNumber. The API key field comes up with the saved key (decrypted by InfobipNumberModel::getEntity()),
 * drawn as a password input with an eye to reveal it (Assets/js/infobip-numbers.js); a blank post keeps the saved key.
 *
 * @extends AbstractType<InfobipNumber>
 */
class InfobipNumberType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // The key goes to the encryption untouched: no tag stripping on it.
        $builder->addEventSubscriber(new CleanFormSubscriber(['plainApiKey' => 'raw']));
        $builder->addEventSubscriber(new FormExitSubscriber('infobip.number', $options));

        $builder->add('name', TextType::class, [
            'label'      => 'mautic.core.name',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control'],
        ]);

        $builder->add('sender', TextType::class, [
            'label'      => 'mautic.infobip.number.sender',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control'],
        ]);

        $builder->add('baseUrl', TextType::class, [
            'label'      => 'mautic.infobip.number.base_url',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control', 'placeholder' => 'xxxxx.api.infobip.com'],
        ]);

        $builder->add('plainApiKey', VisiblePasswordType::class, [
            'label'      => 'mautic.infobip.number.api_key',
            'label_attr' => ['class' => 'control-label'],
            'required'   => false,
            'attr'       => [
                'class'        => 'form-control',
                'autocomplete' => 'new-password',
            ],
        ]);

        $builder->add('optOutKeywords', TextareaType::class, [
            'label'      => 'mautic.infobip.number.optout_keywords',
            'label_attr' => ['class' => 'control-label'],
            'required'   => false,
            'attr'       => [
                'class'    => 'form-control',
                'rows'     => 2,
                'tooltip'  => 'mautic.infobip.number.optout_keywords.help',
            ],
        ]);

        $builder->add('isPublished', YesNoButtonGroupType::class, [
            'label' => 'mautic.core.form.available',
            'data'  => ($options['data'] ?? null) instanceof InfobipNumber ? $options['data']->isPublished(false) : true,
        ]);

        $builder->add('buttons', FormButtonsType::class);

        if (!empty($options['action'])) {
            $builder->setAction($options['action']);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => InfobipNumber::class]);
    }

    public function getBlockPrefix(): string
    {
        return 'infobip_number';
    }
}
