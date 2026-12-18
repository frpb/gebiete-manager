<?php

namespace App\Module\Address\Form;

use App\Module\Address\Entity\Address;
use App\Module\Country\Form\CountryChoiceType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Eingebettetes Adressformular (z. B. im Partnerformular).
 */
final class AddressFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'Empfänger',
                'required' => false,
                'help' => 'Optional, z. B. Firma oder Abteilung.',
            ])
            ->add('street', TextType::class, [
                'label' => 'Straße',
                'empty_data' => '',
            ])
            ->add('postcode', TextType::class, [
                'label' => 'PLZ',
                'empty_data' => '',
            ])
            ->add('location', TextType::class, [
                'label' => 'Ort',
                'empty_data' => '',
            ]);

        // Länderauswahl mit dem bereits zugeordneten Land (auch wenn deaktiviert).
        $builder->addEventListener(FormEvents::PRE_SET_DATA, static function (FormEvent $event): void {
            $address = $event->getData();
            $event->getForm()->add('country', CountryChoiceType::class, [
                'include' => $address instanceof Address ? $address->getCountry() : null,
            ]);
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Address::class,
        ]);
    }
}
