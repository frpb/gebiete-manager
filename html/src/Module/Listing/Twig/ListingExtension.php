<?php

namespace App\Module\Listing\Twig;

use App\Module\Listing\ListState;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class ListingExtension extends AbstractExtension
{
    public function __construct(
        private readonly RequestStack $requestStack,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            // Listenzustand (page/limit/sort/dir) der aktuellen URL, z. B. für „Zurück zur Liste“-Links.
            new TwigFunction('list_query', $this->listQuery(...)),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function listQuery(): array
    {
        $request = $this->requestStack->getCurrentRequest();

        return null === $request ? [] : ListState::extractQuery($request);
    }
}
