<?php

namespace App\Module\Distance\Service;

/** Distance-API nicht nutzbar (kein Token, abgelehnt, nicht erreichbar) – weitere Abfragen sind zwecklos. */
final class DistanceApiException extends \RuntimeException
{
}
