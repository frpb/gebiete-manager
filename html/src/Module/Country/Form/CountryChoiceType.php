<?php

namespace App\Module\Country\Form;

use App\Module\Country\Entity\Country;
use App\Module\Country\Repository\CountryRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Länderauswahl für andere Module: zeigt aktive Länder sowie das über "include" übergebene,
 * bereits zugeordnete Land (auch wenn es inzwischen deaktiviert ist).
 */
final class CountryChoiceType extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'class' => Country::class,
            'include' => null,
            'choice_label' => static fn (Country $country): string => $country->isActive() ? $country->getLabel() : $country->getLabel().' – deaktiviert',
            'label' => 'Land',
            'placeholder' => 'Land wählen',
            // Lazy default: EntityType's own normalizer still turns the closure into a QueryBuilder.
            'query_builder' => static fn (Options $options) => static fn (CountryRepository $repository) => $repository->createSelectableQueryBuilder($options['include']),
        ]);
        $resolver->setAllowedTypes('include', ['null', Country::class]);
    }

    public function getParent(): string
    {
        return EntityType::class;
    }
}
