<?php

namespace App\Module\Partner\Form;

use App\Module\Address\Form\AddressFormType;
use App\Module\Hub\Entity\Hub;
use App\Module\Hub\Repository\HubRepository;
use App\Module\Partner\Entity\Partner;
use App\Module\Product\Entity\Product;
use App\Module\Product\Repository\ProductRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class PartnerFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $partner = $options['data'] ?? null;

        $builder
            ->add('relId', IntegerType::class, [
                'label' => 'Relid',
            ])
            ->add('shortName', TextType::class, [
                'label' => 'Kürzel',
                'required' => false,
                'attr' => ['maxlength' => 5, 'style' => 'text-transform: uppercase'],
            ])
            ->add('name', TextType::class, [
                'label' => 'Name',
                'empty_data' => '',
            ])
            ->add('vatId', TextType::class, [
                'label' => 'USt-ID',
                'required' => false,
                'attr' => ['placeholder' => 'z. B. DE123456789', 'style' => 'text-transform: uppercase'],
            ])
            ->add('phone', TextType::class, [
                'label' => 'Telefon',
                'required' => false,
            ])
            ->add('latitude', NumberType::class, [
                'label' => 'Breitengrad',
                'required' => false,
                'scale' => 6,
                'html5' => true,
                'attr' => ['step' => 'any', 'min' => -90, 'max' => 90, 'placeholder' => 'z. B. 48.137154', 'inputmode' => 'decimal', 'data-partner-location-target' => 'latitude',
                    'data-action' => 'paste->partner-location#paste'],
                'invalid_message' => 'Bitte eine Zahl angeben, z. B. 48.137154.',
            ])
            ->add('longitude', NumberType::class, [
                'label' => 'Längengrad',
                'required' => false,
                'scale' => 6,
                'html5' => true,
                'attr' => ['step' => 'any', 'min' => -180, 'max' => 180, 'placeholder' => 'z. B. 11.576124', 'inputmode' => 'decimal', 'data-partner-location-target' => 'longitude'],
                'invalid_message' => 'Bitte eine Zahl angeben, z. B. 11.576124.',
            ])
            ->add('active', CheckboxType::class, [
                'label' => 'Aktiv',
                'required' => false,
            ])
            ->add('hubs', EntityType::class, [
                'label' => 'Hubs',
                'class' => Hub::class,
                'choice_label' => 'label',
                'query_builder' => static fn (HubRepository $repository) => $repository->createQueryBuilder('h')->orderBy('h.sortOrder')->addOrderBy('h.code'),
                'multiple' => true,
                'expanded' => true,
                'required' => false,
                // Über addHub()/removeHub() setzen.
                'by_reference' => false,
            ])
            ->add('excludedProducts', EntityType::class, [
                'label' => 'Produktausschluss',
                'help' => 'Angehakte Produkte führt der Partner nicht.',
                'class' => Product::class,
                'choice_label' => 'label',
                // Nur aktive Produkte zur Auswahl; Ausschlüsse deaktivierter Produkte bleiben erhalten (siehe POST_SUBMIT).
                'query_builder' => static fn (ProductRepository $repository) => $repository->createQueryBuilder('pr')->where('pr.active = true')->orderBy('pr.sortOrder')->addOrderBy('pr.code'),
                'multiple' => true,
                'expanded' => true,
                'required' => false,
                // Über addExcludedProduct()/removeExcludedProduct() setzen.
                'by_reference' => false,
            ])
            ->add('billingAddress', AddressFormType::class, [
                'label' => false,
            ])
            ->add('hasDeliveryAddress', CheckboxType::class, [
                'label' => 'Abweichende Lieferadresse',
                'mapped' => false,
                'required' => false,
                'data' => $partner instanceof Partner && $partner->hasDeliveryAddress(),
            ])
            ->add('deliveryAddress', AddressFormType::class, [
                'label' => false,
                'required' => false,
            ]);

        // Ohne Haken wird keine Lieferadresse gespeichert (eine bestehende wird entfernt).
        $builder->addEventListener(FormEvents::SUBMIT, static function (FormEvent $event): void {
            $form = $event->getForm();
            $partner = $event->getData();
            if (!$partner instanceof Partner) {
                return;
            }

            if (true !== $form->get('hasDeliveryAddress')->getData()) {
                $partner->setDeliveryAddress(null);
            } elseif (null === $partner->getDeliveryAddress()) {
                $form->get('deliveryAddress')->addError(new FormError('Bitte die Lieferadresse ausfüllen oder den Haken entfernen.'));
            }
        });

        // Deaktivierte Produkte stehen nicht zur Auswahl; ein schon gespeicherter Ausschluss dafür bleibt trotzdem erhalten.
        $inactiveExcluded = $partner instanceof Partner
            ? array_values(array_filter($partner->getExcludedProducts()->toArray(), static fn (Product $product): bool => !$product->isActive()))
            : [];
        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event) use ($inactiveExcluded): void {
            $data = $event->getData();
            if ($data instanceof Partner) {
                foreach ($inactiveExcluded as $product) {
                    $data->addExcludedProduct($product);
                }
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Partner::class,
        ]);
    }
}
