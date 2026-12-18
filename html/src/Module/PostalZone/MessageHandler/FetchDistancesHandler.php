<?php

namespace App\Module\PostalZone\MessageHandler;

use App\Module\PostalZone\Message\FetchDistancesMessage;
use App\Module\PostalZone\Service\DistanceJob;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class FetchDistancesHandler
{
    public function __construct(private readonly DistanceJob $job)
    {
    }

    public function __invoke(FetchDistancesMessage $message): void
    {
        @set_time_limit(0);
        $this->job->runChunk($message->jobId);
    }
}
