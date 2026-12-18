<?php

namespace App\Module\PostalZone\Message;

/** Einen Durchgang der Entfernungsabfrage abarbeiten (DistanceJob, Transport "async"). */
final class FetchDistancesMessage
{
    public function __construct(public readonly string $jobId)
    {
    }
}
