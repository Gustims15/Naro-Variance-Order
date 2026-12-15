<?php

namespace App\Support\Queue;

use Illuminate\Queue\Jobs\DatabaseJob;

final class FoundationDatabaseJob extends DatabaseJob
{
    public function fail($e = null): void
    {
        $this->database->getDatabase()->transaction(fn () => parent::fail($e));
    }
}
