<?php

namespace App\Module\Zone\Form;

use App\Module\Partner\Entity\Partner;
use App\Module\Product\Entity\Product;
use App\Module\Zone\Entity\Zone;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;

final class ZoneFormType extends AbstractType
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * Feldnamen bleiben "zone[...]" wie vor der Umbenennung der Klasse.
     */
    public function getBlockPrefix(): string
    {
        return 'zone';
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // Das Land ist nicht Teil des Formulars: Neue Einträge erhalten das Land aus dem Filter,
        // bestehende behalten ihr Land.
        $builder
            ->add('zipFrom', TextType::class, [
                'label' => 'PLZ von',
                'required' => false,
                'constraints' => [
                    new Length(max: 10, maxMessage: 'Die PLZ darf höchstens {{ limit }} Zeichen lang sein.'),
                ],
            ])
            ->add('zipTo', TextType::class, [
                'label' => 'PLZ bis',
                'required' => false,
                'constraints' => [
                    new Length(max: 10, maxMessage: 'Die PLZ darf höchstens {{ limit }} Zeichen lang sein.'),
                ],
            ])
            // Gültigkeit wird nicht bearbeitet: Neue Einträge erhalten den Standardzeitraum (Zone::applyDefaultPeriod()).
            ->add('value', TextType::class, [
                'label' => 'Wert',
                'required' => false,
                'help' => 'Zustellung/Abholung: Laufzeit in Stunden (nur Zahl). Produktausschluss: Produkte aus der Produktliste mit | trennen, z. B. OEC08|OEC12. Verteiler-/Abholgebiet: Systempartner-Kürzel (1–5 Zeichen).',
                'constraints' => [
                    new Length(max: 255, maxMessage: 'Der Wert darf höchstens {{ limit }} Zeichen lang sein.'),
                ],
            ]);

        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event): void {
            $form = $event->getForm();
            $value = $form->get('value')->getData();
            $zone = $form->getData();
            $value = null === $value ? '' : trim((string) $value);

            if ($zone->isHourType() && '' !== $value && !preg_match('/^\d+$/', $value)) {
                $form->get('value')->addError(new FormError('Die Laufzeit muss eine ganze Zahl in Stunden sein, z. B. 24.'));
            }

            if ($zone->isPartnerType()) {
                if ('' === $value) {
                    $form->get('value')->addError(new FormError('Bitte das Kürzel des Systempartners angeben.'));
                } elseif (!preg_match('/^[A-Z0-9]{1,5}$/i', $value)) {
                    // Wie das Partner-Kürzel (rel_bez): 1–5 Zeichen, z. B. F, HB, ABC.
                    $form->get('value')->addError(new FormError('Das Systempartner-Kürzel muss 1 bis 5 Zeichen lang sein (Buchstaben/Ziffern), z. B. ABC.'));
                } elseif (null === $partner = $this->entityManager->getRepository(Partner::class)->findOneBy(['shortName' => strtoupper($value)])) {
                    // Nur Kürzel aus der Partnerliste.
                    $form->get('value')->addError(new FormError(sprintf('Einen Systempartner mit dem Kürzel „%s“ gibt es nicht. Bitte einen Partner aus der Liste wählen.', strtoupper($value))));
                } else {
                    // Gespeichert wird der Verweis auf den Partner (zon_relid), nicht das Kürzel.
                    $zone->setPartner($partner);
                }
            }

            if ($zone->isProductType()) {
                $codes = array_values(array_unique(array_filter(array_map(
                    static fn (string $code): string => strtoupper(trim($code)),
                    explode('|', $value),
                ), static fn (string $code): bool => '' !== $code)));
                $products = [] === $codes ? [] : $this->entityManager->getRepository(Product::class)->findBy(['code' => $codes]);
                $missing = array_diff($codes, array_map(static fn (Product $product): string => $product->getCode(), $products));

                if ([] === $codes) {
                    $form->get('value')->addError(new FormError('Bitte mindestens ein Produkt angeben, z. B. OEC08 oder OEC08|OEC12.'));
                } elseif ([] !== $missing) {
                    $form->get('value')->addError(new FormError(sprintf(
                        1 === count($missing) ? 'Das Produkt „%s“ gibt es nicht. Bitte Produkte aus der Produktliste wählen.' : 'Die Produkte „%s“ gibt es nicht. Bitte Produkte aus der Produktliste wählen.',
                        implode('“, „', $missing),
                    )));
                } else {
                    // Gespeichert werden die Verweise auf die Produkte (szon_zone_product), nicht der Text.
                    $zone->setProducts($products);
                }
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Zone::class,
        ]);
    }
}
