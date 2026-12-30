<?php

namespace App\Support\Cv;

use Illuminate\Validation\Rules\File;

final class CvUploadFile
{
    public const int MAX_BYTES = 2 * 1024 * 1024;

    public static function rules(): array
    {
        return ['required', File::types(['xls', 'xlsx', 'xlsm'])->max(self::MAX_BYTES / 1024), 'extensions:xls,xlsx,xlsm'];
    }
}
