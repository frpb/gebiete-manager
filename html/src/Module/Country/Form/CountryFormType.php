<?php

namespace App\Module\Country\Form;

use App\Module\Country\Entity\Country;
use App\Module\Country\VehicleCountryCode;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\CountryType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Intl\Countries;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class CountryFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('code', CountryType::class, [
                'label' => 'Land (ISO-Code)',
                // Der Code ist Primärschlüssel und bei bestehenden Ländern nicht änderbar.
                'disabled' => $options['is_edit'],
                'placeholder' => 'Land wählen',
                'choice_translation_locale' => 'de',
                'choice_label' => static fn (string $code): string => sprintf('%s (%s)', Countries::getName($code, 'de'), $code),
            ])
            ->add('name', TextType::class, [
                'label' => 'Anzeigename',
                'required' => false,
                'help' => 'Leer lassen, um den deutschen Standardnamen zu verwenden.',
                'empty_data' => '',
            ])
            ->add('plateCode', TextType::class, [
                'label' => 'Länderkennzeichen',
                'required' => false,
                'help' => 'Internationales Kfz-Kennzeichen, z. B. D, A oder CH. Leer lassen, um das übliche Kennzeichen zu übernehmen.',
                'attr' => ['maxlength' => 3, 'style' => 'text-transform: uppercase; max-width: 6rem', 'autocomplete' => 'off'],
            ])
            ->add('active', CheckboxType::class, [
                'label' => 'Aktiv',
                'required' => false,
                'help' => 'Deaktivierte Länder stehen bei Zonen und Partnern nicht mehr zur Auswahl.',
            ]);

        // Ohne eigenen Namen wird der deutsche Standardname des gewählten Landes übernommen.
        $builder->addEventListener(FormEvents::SUBMIT, static function (FormEvent $event): void {
            $country = $event->getData();
            if ($country instanceof Country && '' === $country->getName() && Countries::exists($country->getCode())) {
                $country->setName(Countries::getName($country->getCode(), 'de'));
            }
            // Ohne Länderkennzeichen wird das übliche Kfz-Kennzeichen übernommen (falls bekannt).
            if ($country instanceof Country && null === $country->getPlateCode()) {
                $country->setPlateCode(VehicleCountryCode::forIso($country->getCode()));
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Country::class,
            'is_edit' => false,
        ]);
        $resolver->setAllowedTypes('is_edit', 'bool');
    }
}
