<?php

namespace App\Process;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A CSV for somebody to open in a spreadsheet: the missed deadlines list (module 13) and an
 * exit's settlement for payroll (module 11).
 *
 * Every cell goes through {@see self::asText()} here, so a name or a reason typed as a formula
 * reaches the spreadsheet as words in whichever download it is in.
 */
final class CsvFile
{
    /**
     * @param  list<string>  $heading
     * @param  iterable<list<string>>  $rows
     */
    public static function download(string $name, array $heading, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($heading, $rows): void {
            $out = fopen('php://output', 'w');

            // Excel reads a file as UTF-8 only when it starts with this mark.
            fwrite($out, "\xEF\xBB\xBF");

            foreach ([$heading, ...$rows] as $row) {
                fputcsv($out, array_map(self::asText(...), $row), escape: '');
            }

            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** A cell a spreadsheet would run as a formula, made to read as text. */
    private static function asText(string $cell): string
    {
        return preg_match('/^[=+\-@\t\r]/', $cell) === 1 ? "'".$cell : $cell;
    }
}
