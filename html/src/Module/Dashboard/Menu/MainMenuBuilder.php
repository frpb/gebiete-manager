<?php

namespace App\Module\Dashboard\Menu;

use App\Module\Authentication\EventSubscriber\MapViewerAccessSubscriber;
use App\Module\Zone\Service\VersionChangeTracker;
use Knp\Menu\Attribute\AsMenuBuilder;
use Knp\Menu\FactoryInterface;
use Knp\Menu\ItemInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class MainMenuBuilder
{
    public function __construct(
        #[Autowire(service: 'knp_menu.factory')]
        private readonly FactoryInterface $factory,
        private readonly Security $security,
        private readonly VersionChangeTracker $changeTracker,
    ) {
    }

    /**
     * Anzahl der Änderungen seit der zuletzt angelegten Version als Zähler am Menüpunkt (nur für Bearbeiter).
     */
    private function markChanges(ItemInterface $menu): void
    {
        if (!$this->security->isGranted('ROLE_ZONE_EDIT') || null === $baseline = $this->changeTracker->baseline()) {
            return;
        }
        $items = ['zones' => 'zones', 'postal_zones' => 'postalZones', 'international_zones' => 'internationalZones', 'surcharges' => 'surcharges', 'partners' => 'partners', 'hubs' => 'hubs', 'products' => 'products'];
        foreach ($this->changeTracker->counts() as $area => $count) {
            $item = $menu->getChild((string) array_search($area, $items, true));
            $item?->setExtra('changes', $count);
            $item?->setExtra('changesTitle', sprintf('%d %s seit Version gültig ab %s', $count, 1 === $count ? 'Änderung' : 'Änderungen', $baseline['validTo']->format('d.m.Y')));
        }
    }

    #[AsMenuBuilder(name: 'main')]
    public function mainMenu(array $options): ItemInterface
    {
        $menu = $this->factory->createItem('root', [
            'childrenAttributes' => ['class' => 'nav flex-column'],
        ]);

        // Berechtigung "nur Karte" (ROLE_MAP_VIEWER): nur die Karte im Menü.
        if (MapViewerAccessSubscriber::isMapViewerOnly($this->security)) {
            $menu->addChild('map', [
                'route' => 'app_postal_area_map',
                'label' => 'Karte-DE',
                'attributes' => ['class' => 'nav-item'],
                'linkAttributes' => ['class' => 'nav-link'],
                'extras' => ['icon' => 'layers', 'routes' => [['pattern' => '#^app_postal_area_map#']]],
            ]);

            return $menu;
        }

        $menu->addChild('dashboard', [
            'route' => 'app_dashboard',
            'label' => 'Dashboard',
            'attributes' => ['class' => 'nav-item'],
            'linkAttributes' => ['class' => 'nav-link'],
            'extras' => ['icon' => 'home'],
        ]);

        if ($this->security->isGranted('ROLE_ADMIN')) {
            $menu->addChild('users', [
                'route' => 'app_authentication_user_index',
                'label' => 'Benutzer',
                'attributes' => ['class' => 'nav-item'],
                'linkAttributes' => ['class' => 'nav-link'],
                'extras' => [
                    'icon' => 'users',
                    'routes' => [['pattern' => '#^app_authentication_user_#']],
                ],
            ]);
        }

        // Administration (Importe, Datensicherung, Schnittstellen) direkt unter "Benutzer".
        if ($this->security->isGranted('ROLE_ZONE_EDIT') || $this->security->isGranted('ROLE_ADMIN')) {
            $menu->addChild('administration', [
                'route' => 'app_administration',
                'label' => 'Administration',
                'attributes' => ['class' => 'nav-item'],
                'linkAttributes' => ['class' => 'nav-link'],
                'extras' => [
                    'icon' => 'settings',
                    'routes' => [['pattern' => '#^app_administration#']],
                ],
            ]);
        }

        if ($this->security->isGranted('ROLE_ZONE_EDIT')) {

            $menu->addChild('countries', [
                'route' => 'app_country_index',
                'label' => 'Länder',
                // Linie trennt die Stammdaten (Länder … Produkte) von Dashboard/Benutzer.
                'attributes' => ['class' => 'nav-item app-nav-divider'],
                'linkAttributes' => ['class' => 'nav-link'],
                'extras' => [
                    'icon' => 'globe',
                    'routes' => [['pattern' => '#^app_country_#']],
                ],
            ]);

            $menu->addChild('partners', [
                'route' => 'app_partner_index',
                'label' => 'Partner',
                'attributes' => ['class' => 'nav-item'],
                'linkAttributes' => ['class' => 'nav-link'],
                'extras' => [
                    'icon' => 'building',
                    'routes' => [['pattern' => '#^app_partner_#']],
                ],
            ]);

            $menu->addChild('hubs', [
                'route' => 'app_hub_index',
                'label' => 'Hubs',
                'attributes' => ['class' => 'nav-item'],
                'linkAttributes' => ['class' => 'nav-link'],
                'extras' => [
                    'icon' => 'hub',
                    'routes' => [['pattern' => '#^app_hub_#']],
                ],
            ]);

            $menu->addChild('products', [
                'route' => 'app_product_index',
                'label' => 'Produkte',
                'attributes' => ['class' => 'nav-item'],
                'linkAttributes' => ['class' => 'nav-link'],
                'extras' => [
                    'icon' => 'package',
                    'routes' => [['pattern' => '#^app_product_#']],
                ],
            ]);
        }

        // Unterer Bereich, mit einer Linie abgetrennt (app-nav-divider): Postleitzahlen, PLZ-Bereiche, PLZ-Zuordnung.
        // Postleitzahlen der Deutschen Post: nur lesen, für alle angemeldeten Benutzer.
        $menu->addChild('postal_codes', [
            'route' => 'app_postal_code_index',
            'label' => 'Postleitzahlen',
            'attributes' => ['class' => 'nav-item app-nav-divider'],
            'linkAttributes' => ['class' => 'nav-link'],
            'extras' => [
                'icon' => 'mail',
                'routes' => [['pattern' => '#^app_postal_code_#']],
            ],
        ]);

        // Zonen ansehen (Lese-Modus) darf jeder angemeldete Benutzer, bearbeiten nur mit ROLE_ZONE_EDIT.
        $menu->addChild('zones', [
            'route' => 'app_zone_index',
            'label' => 'PLZ-Bereiche',
            'attributes' => ['class' => 'nav-item'],
            'linkAttributes' => ['class' => 'nav-link'],
            'extras' => [
                'icon' => 'map',
                'routes' => [['pattern' => '#^app_zone_#']],
            ],
        ]);

        // PLZ-Zuordnung (Zonenwerte je PLZ und Ort): ansehen alle, bearbeiten/übernehmen mit ROLE_ZONE_EDIT.
        $menu->addChild('postal_zones', [
            'route' => 'app_postal_zone_index',
            'label' => 'PLZ-Zuordnung',
            'attributes' => ['class' => 'nav-item'],
            'linkAttributes' => ['class' => 'nav-link'],
            'extras' => [
                'icon' => 'pin',
                'routes' => [['pattern' => '#^app_postal_zone_#']],
            ],
        ]);

        // Internationale Zonen (PLZ-Bereich → Zone je Land): ansehen alle, bearbeiten mit ROLE_ZONE_EDIT.
        $menu->addChild('international_zones', [
            'route' => 'app_international_zone_index',
            'label' => 'Internationale Zonen',
            'attributes' => ['class' => 'nav-item'],
            'linkAttributes' => ['class' => 'nav-link'],
            'extras' => [
                'icon' => 'globe',
                'routes' => [['pattern' => '#^app_international_zone_#']],
            ],
        ]);

        // Aufschläge (Ballungsraum, Gebietszuschlag, Maut …): ansehen alle, bearbeiten mit ROLE_ZONE_EDIT.
        $menu->addChild('surcharges', [
            'route' => 'app_surcharge_index',
            'label' => 'Aufschläge',
            'attributes' => ['class' => 'nav-item'],
            'linkAttributes' => ['class' => 'nav-link'],
            'extras' => [
                'icon' => 'package',
                'routes' => [['pattern' => '#^app_surcharge_#']],
            ],
        ]);

        // Deutschlandkarte mit PLZ-Gebieten je Partner (Verteiler-/Abholgebiet): ansehen alle; eigener Bereich unter einer Linie.
        $menu->addChild('map', [
            'route' => 'app_postal_area_map',
            'label' => 'Karte-DE',
            'attributes' => ['class' => 'nav-item app-nav-divider'],
            'linkAttributes' => ['class' => 'nav-link'],
            'extras' => [
                'icon' => 'layers',
                'routes' => [['pattern' => '#^app_postal_area_map#']],
            ],
        ]);

        $this->markChanges($menu);

        return $menu;
    }
}
