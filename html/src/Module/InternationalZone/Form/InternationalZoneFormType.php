<?php

namespace App\Module\InternationalZone\Form;

use App\Module\InternationalZone\Entity\InternationalZone;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class InternationalZoneFormType extends AbstractType
{
    public function getBlockPrefix(): string
    {
        return 'international_zone';
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('countryCode', TextType::class, ['label' => 'Land', 'empty_data' => ''])
            ->add('zipFrom', TextType::class, ['label' => 'PLZ von', 'empty_data' => ''])
            ->add('zipTo', TextType::class, ['label' => 'PLZ bis', 'empty_data' => ''])
            ->add('zone', IntegerType::class, ['label' => 'Zone', 'invalid_message' => 'Die Zone muss eine ganze Zahl sein.']);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => InternationalZone::class,
            'csrf_token_id' => 'international_zone',
        ]);
    }
}
