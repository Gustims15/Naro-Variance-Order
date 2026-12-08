<?php

namespace App\Support\Cv;

use RuntimeException;

final class CvPreviewChanged extends RuntimeException
{
    public function __construct(public readonly CvPreview $preview)
    {
        parent::__construct('The CV preview changed. Confirm the new preview before committing.');
    }
}
