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
            if (fread($stream, 3) !== "\xEF\xBB\xBF") {
                rewind($stream);
            }

            if ($this->readField($stream) !== 'key') {
                throw ValidationException::withMessages(['file' => 'The CSV must start with a single key header.']);
            }

            $rows = [];

            for ($number = 2; ($field = $this->readField($stream)) !== false; $number++) {
                if ($number > 1001) {
                    throw ValidationException::withMessages(['file' => 'The CSV may contain at most 1,000 data records.']);
                }

                $rows[$number] = $field;
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    /** @param resource $stream */
    private function readField($stream): string|false|null
    {
        $offset = ftell($stream);
        $fields = fgetcsv($stream, escape: '');

        if ($fields === false) {
            return false;
        }

        if (count($fields) !== 1 || $fields[0] === null) {
            return null;
        }

        // fgetcsv also accepts an unclosed quote. Import only complete CSV records.
        $raw = rtrim(stream_get_contents($stream, ftell($stream) - $offset, $offset), "\r\n");

        return preg_match('/\A(?:"(?:[^"]|"")*"|[^",\r\n]*)\z/', $raw) === 1 ? $fields[0] : null;
    }
}
