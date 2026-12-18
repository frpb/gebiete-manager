<?php

namespace App\Module\Surcharge\Form;

use App\Module\Surcharge\Entity\Surcharge;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class SurchargeFormType extends AbstractType
{
    public function getBlockPrefix(): string
    {
        return 'surcharge';
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('countryCode', TextType::class, ['label' => 'Land', 'empty_data' => ''])
            ->add('postalCode', TextType::class, ['label' => 'PLZ von', 'required' => false])
            ->add('postalCodeTo', TextType::class, ['label' => 'PLZ bis', 'required' => false])
            ->add('type', ChoiceType::class, [
                'label' => 'Art',
                'choices' => ['Prozent' => Surcharge::TYPE_PERCENT, 'Betrag' => Surcharge::TYPE_AMOUNT],
            ])
            // Komma oder Punkt als Dezimaltrenner; gespeichert als Text (DECIMAL), damit nichts gerundet wird.
            ->add('value', NumberType::class, [
                'label' => 'Wert',
                'input' => 'string',
                'scale' => 5,
                'html5' => false,
                'invalid_message' => 'Bitte eine Zahl angeben, z. B. 20 oder 2,67.',
            ])
            ->add('label', TextType::class, ['label' => 'Bezeichnung', 'empty_data' => '']);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Surcharge::class,
            'csrf_token_id' => 'surcharge',
        ]);
    }
}
