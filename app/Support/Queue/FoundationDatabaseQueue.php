<?php

namespace App\Support\Queue;

use Illuminate\Queue\DatabaseQueue;

final class FoundationDatabaseQueue extends DatabaseQueue
{
    protected function marshalJob($queue, $job): FoundationDatabaseJob
    {
        return new FoundationDatabaseJob($this->container, $this, $this->markJobAsReserved($job), $this->connectionName, $queue);
    }
}
