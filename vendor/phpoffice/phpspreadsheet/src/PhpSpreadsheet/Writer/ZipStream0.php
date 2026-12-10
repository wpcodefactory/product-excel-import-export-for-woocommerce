<?php

namespace WPFactory\PEIE\Vendor\PhpOffice\PhpSpreadsheet\Writer;

use WPFactory\PEIE\Vendor\ZipStream\Option\Archive;
use WPFactory\PEIE\Vendor\ZipStream\ZipStream;

class ZipStream0
{
    /**
     * @param resource $fileHandle
     */
    public static function newZipStream($fileHandle): ZipStream
    {
        return class_exists(Archive::class) ? ZipStream2::newZipStream($fileHandle) : ZipStream3::newZipStream($fileHandle);
    }
}
