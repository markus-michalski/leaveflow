<?php

declare(strict_types=1);

/*
 * This file is part of LeaveFlow.
 *
 * (c) Markus Michalski <ich@markus-michalski.net>
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace App\Presentation\Csv;

/**
 * Builds a CSV download in memory. At the sizes LeaveFlow exports (a few
 * hundred rows) a string body is simpler than a StreamedResponse and keeps
 * the functional tests free of output-buffer handling.
 */
final class CsvBuilder
{
    /**
     * Starts with a UTF-8 BOM so Excel and Numbers show umlauts on first open.
     *
     * @param list<string>         $header
     * @param iterable<list<string>> $rows
     */
    public static function build(array $header, iterable $rows, string $separator, string $escape): string
    {
        $handle = fopen('php://temp', 'r+');
        if (false === $handle) {
            throw new \RuntimeException('Could not open temp stream for CSV export.');
        }

        try {
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, $header, $separator, '"', $escape);
            foreach ($rows as $row) {
                fputcsv($handle, $row, $separator, '"', $escape);
            }
            rewind($handle);

            return (string) stream_get_contents($handle);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Prefixes a cell that a spreadsheet would read as a formula.
     */
    public static function sanitizeCell(string $value): string
    {
        if ('' !== $value && str_contains("=+-@\t\r", $value[0])) {
            return "'".$value;
        }

        return $value;
    }
}
