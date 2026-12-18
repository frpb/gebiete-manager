<?php

namespace App\Module\Hub\Form;

use App\Module\Hub\Entity\Hub;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class HubFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('code', TextType::class, [
                'label' => 'Kürzel',
                // Das Kürzel ist Primärschlüssel und bei bestehenden Hubs nicht änderbar.
                'disabled' => $options['is_edit'],
                'empty_data' => '',
                'attr' => ['maxlength' => 5, 'style' => 'text-transform: uppercase', 'placeholder' => 'z. B. ZUB'],
            ])
            ->add('name', TextType::class, [
                'label' => 'Name',
                'empty_data' => '',
                'attr' => ['placeholder' => 'z. B. Zentralhub I'],
            ])
            ->add('sortOrder', IntegerType::class, [
                'label' => 'Reihenfolge',
                'help' => 'Bestimmt die Reihenfolge der Hub-Spalten in der Partnerliste (kleinere Zahl zuerst).',
            ])
            // Standort für die Karte-DE (optional, beide oder keiner).
            ->add('latitude', NumberType::class, [
                'label' => 'Breitengrad',
                'required' => false,
                'scale' => 6,
                'html5' => true,
                'attr' => ['step' => 'any', 'min' => -90, 'max' => 90, 'placeholder' => 'z. B. 50.677074', 'inputmode' => 'decimal'],
                'invalid_message' => 'Bitte eine Zahl angeben, z. B. 50.677074.',
            ])
            ->add('longitude', NumberType::class, [
                'label' => 'Längengrad',
                'required' => false,
                'scale' => 6,
                'html5' => true,
                'attr' => ['step' => 'any', 'min' => -180, 'max' => 180, 'placeholder' => 'z. B. 9.601950', 'inputmode' => 'decimal'],
                'invalid_message' => 'Bitte eine Zahl angeben, z. B. 9.601950.',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Hub::class,
            'is_edit' => false,
        ]);
        $resolver->setAllowedTypes('is_edit', 'bool');
    }
}
