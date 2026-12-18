<?php

namespace App\Module\Surcharge\Form;

use App\Module\Partner\Entity\Partner;
use App\Module\Surcharge\Entity\Surcharge;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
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
            // Land leer nur zusammen mit einem Partner (Prüfung in Surcharge::validateRange).
            ->add('countryCode', TextType::class, ['label' => 'Land', 'required' => false])
            // Partner gesetzt = Aufschlag für alle Gebiete, die der Partner zustellt (Land und PLZ leer).
            ->add('partner', EntityType::class, [
                'label' => 'Partner',
                'class' => Partner::class,
                'required' => false,
                'placeholder' => '–',
                'choice_label' => static fn (Partner $partner): string => $partner->getLabel(),
                'query_builder' => static fn (EntityRepository $repository) => $repository->createQueryBuilder('p')
                    ->orderBy('p.shortName')->addOrderBy('p.name'),
            ])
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
