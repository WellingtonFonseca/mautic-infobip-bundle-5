<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Form\Type;

use Mautic\CoreBundle\Form\EventListener\CleanFormSubscriber;
use Mautic\CoreBundle\Form\EventListener\FormExitSubscriber;
use Mautic\CoreBundle\Form\Type\FormButtonsType;
use Mautic\CoreBundle\Form\Type\YesNoButtonGroupType;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Create/edit form of an InfobipNumber. The API key is write-only: the field always comes up blank (the key is never
 * sent back to the browser) and a blank post keeps the saved key.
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
            'attr'       => ['class' => 'form-control', 'tooltip' => 'mautic.infobip.number.sender.help'],
        ]);

        $builder->add('baseUrl', TextType::class, [
            'label'      => 'mautic.infobip.number.base_url',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control', 'placeholder' => 'xxxxx.api.infobip.com', 'tooltip' => 'mautic.infobip.number.base_url.help'],
        ]);

        $isSaved = ($options['data'] ?? null) instanceof InfobipNumber && null !== $options['data']->getId();

        $builder->add('plainApiKey', PasswordType::class, [
            'label'      => 'mautic.infobip.number.api_key',
            'label_attr' => ['class' => 'control-label'],
            'required'   => false,
            'always_empty' => true,
            'attr'       => [
                'class'        => 'form-control',
                'autocomplete' => 'new-password',
                'placeholder'  => $isSaved ? '••••••••••••' : '',
                'tooltip'      => $isSaved ? 'mautic.infobip.number.api_key.help_saved' : 'mautic.infobip.number.api_key.help',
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
