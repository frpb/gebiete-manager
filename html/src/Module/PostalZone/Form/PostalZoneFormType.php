<?php

namespace App\Module\PostalZone\Form;

use App\Module\Partner\Entity\Partner;
use App\Module\PostalZone\Entity\PostalZone;
use App\Module\Product\Entity\Product;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Zeile der PLZ-Zuordnung bearbeiten. Land, PLZ und Ort kommen aus den Postleitzahlen und bleiben fest.
 * Alle Werte dürfen leer sein. Eingabe wie in der Zonenliste: Stunden als Zahl, Partner per Kürzel,
 * Produkte mit | getrennt (z. B. OEC08|OEC12).
 */
final class PostalZoneFormType extends AbstractType
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function getBlockPrefix(): string
    {
        return 'postal_zone';
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        foreach (['deliveryHours', 'pickupHours', 'products', 'deliveryPartner', 'pickupPartner'] as $field) {
            $builder->add($field, TextType::class, ['mapped' => false, 'required' => false]);
        }

        $builder->addEventListener(FormEvents::POST_SET_DATA, static function (FormEvent $event): void {
            $zone = $event->getData();
            if (!$zone instanceof PostalZone) {
                return;
            }
            $form = $event->getForm();
            $form->get('deliveryHours')->setData($zone->getDeliveryHours());
            $form->get('pickupHours')->setData($zone->getPickupHours());
            $form->get('products')->setData(implode('|', $zone->getProductCodes()));
            $form->get('deliveryPartner')->setData($zone->getDeliveryPartner()?->getShortName());
            $form->get('pickupPartner')->setData($zone->getPickupPartner()?->getShortName());
        });

        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event): void {
            $form = $event->getForm();
            /** @var PostalZone $zone */
            $zone = $form->getData();

            $deliveryHours = $this->hours($form->get('deliveryHours'));
            $pickupHours = $this->hours($form->get('pickupHours'));
            $deliveryPartner = $this->partner($form->get('deliveryPartner'));
            $pickupPartner = $this->partner($form->get('pickupPartner'));
            $products = $this->products($form->get('products'));

            if (count($form->getErrors(true)) > 0) {
                return;
            }
            $zone->setDeliveryHours($deliveryHours);
            $zone->setPickupHours($pickupHours);
            $zone->setDeliveryPartner($deliveryPartner);
            $zone->setPickupPartner($pickupPartner);
            $zone->setProducts($products);
            $zone->markEdited();
        });
    }

    private function hours(FormInterface $field): ?int
    {
        $value = trim((string) $field->getData());
        if ('' === $value) {
            return null;
        }
        if (!preg_match('/^\d{1,4}$/', $value)) {
            $field->addError(new FormError('Die Laufzeit muss eine ganze Zahl in Stunden sein, z. B. 24.'));

            return null;
        }

        return (int) $value;
    }

    private function partner(FormInterface $field): ?Partner
    {
        $value = strtoupper(trim((string) $field->getData()));
        if ('' === $value) {
            return null;
        }
        $partner = $this->entityManager->getRepository(Partner::class)->findOneBy(['shortName' => $value]);
        if (null === $partner) {
            $field->addError(new FormError(sprintf('Einen Systempartner mit dem Kürzel „%s“ gibt es nicht.', $value)));
        }

        return $partner;
    }

    /**
     * @return list<Product>
     */
    private function products(FormInterface $field): array
    {
        $codes = array_values(array_unique(array_filter(array_map(
            static fn (string $code): string => strtoupper(trim($code)),
            explode('|', (string) $field->getData()),
        ), static fn (string $code): bool => '' !== $code)));
        if ([] === $codes) {
            return [];
        }
        $products = $this->entityManager->getRepository(Product::class)->findBy(['code' => $codes]);
        $missing = array_diff($codes, array_map(static fn (Product $product): string => $product->getCode(), $products));
        if ([] !== $missing) {
            $field->addError(new FormError(sprintf(
                1 === count($missing) ? 'Das Produkt „%s“ gibt es nicht.' : 'Die Produkte „%s“ gibt es nicht.',
                implode('“, „', $missing),
            )));
        }

        return $products;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => PostalZone::class,
        ]);
    }
}
