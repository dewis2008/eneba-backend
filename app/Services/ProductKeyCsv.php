<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class ProductKeyCsv
{
    /** @return array<int, string|null> */
    public function read(UploadedFile $file): array
    {
        $stream = fopen($file->getPathname(), 'rb');

        try {
            // Skip the optional UTF-8 byte order mark before checking the header //
            if (fread($stream, 3) !== "\xEF\xBB\xBF") {
                rewind($stream);
            }

            if ($this->readField($stream) !== 'key') {
                throw ValidationException::withMessages(['file' => 'The CSV must start with a single key header.']);
            }

            $rows = [];

            // Track physical row numbers for import errors and enforce the batch limit //
            for ($number = 2; ($field = $this->readField($stream)) !== false; $number++) {
                if ($number > 1001) {
                    throw ValidationException::withMessages(['file' => 'The CSV may contain at most 1,000 data records.']);
                }

                $rows[$number] = $field;
            }

            return $rows;
        } finally {
            // Close the upload stream on both success and validation failure //
            fclose($stream);
        }
    }

    /** @param resource $stream */
    private function readField($stream): string|false|null
    {
        $line = fgets($stream);

        if ($line === false) {
            return false;
        }

        // Read keys one line at a time so an unclosed quote cannot consume the next key //
        $record = rtrim($line, "\r\n");

        return preg_match('/\A(?:"(?:[^"\r\n]++|"")*"|[^",\r\n]*)\z/', $record) === 1
            ? str_getcsv($record, escape: '')[0]
            : null;
    }
}
