<?php

namespace App\Support\Queue;

use Illuminate\Queue\Jobs\DatabaseJob;

final class FoundationDatabaseJob extends DatabaseJob
{
    public function fail($e = null): void
    {
        // Keep native reservation deletion, the business failure hook, and JobFailed listeners atomic.
        $this->database->getDatabase()->transaction(fn () => parent::fail($e));
    }
}
