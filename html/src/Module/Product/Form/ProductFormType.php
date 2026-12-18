<?php

namespace App\Module\Product\Form;

use App\Module\Product\Entity\Product;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class ProductFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('code', TextType::class, [
                'label' => 'Produktcode',
                // Der Code ist Primärschlüssel und bei bestehenden Produkten nicht änderbar.
                'disabled' => $options['is_edit'],
                'empty_data' => '',
                'attr' => ['maxlength' => 10, 'style' => 'text-transform: uppercase', 'placeholder' => 'z. B. OEC08'],
            ])
            ->add('name', TextType::class, [
                'label' => 'Bezeichnung',
                'required' => false,
                'help' => 'Optional.',
            ])
            ->add('active', CheckboxType::class, [
                'label' => 'Aktiv',
                'required' => false,
                'help' => 'Deaktivierte (alte) Produkte stehen im Download osl_gebiete überall auf 0.',
            ])
            ->add('sortOrder', IntegerType::class, [
                'label' => 'Reihenfolge',
                'help' => 'Reihenfolge in Listen und bei der Auswahl am Partner (kleinere Zahl zuerst).',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Product::class,
            'is_edit' => false,
        ]);
        $resolver->setAllowedTypes('is_edit', 'bool');
    }
}
