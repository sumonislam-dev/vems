<?php

namespace App\Imports\Concerns;

use DateTimeImmutable;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Turns raw spreadsheet cells into the strings the import rules expect:
 * trimmed text, Y-m-d dates and H:i times, whether the cell was typed as
 * text or formatted as a date/time in Excel.
 */
trait ReadsSpreadsheetCells
{
    /**
     * Cells come back as numbers for numeric-looking values (phone numbers,
     * employee ids) and missing columns are absent; make every expected
     * column a trimmed string (or null).
     *
     * @param  array<int, string>  $columns
     */
    private function trimColumns(array $data, array $columns): array
    {
        foreach ($columns as $column) {
            $value = isset($data[$column]) ? trim((string) $data[$column]) : '';
            $data[$column] = $value === '' ? null : $value;
        }

        return $data;
    }

    /**
     * An Excel date cell (a serial number) or text like 2027-12-31,
     * 31/12/2027 or 31-12-2027 => "2027-12-31"; anything else is left as
     * typed so the date rule reports it.
     */
    private function toDate(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_numeric($value)) {
            return ExcelDate::excelToDateTimeObject((float) $value)->format('Y-m-d');
        }

        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $value);
            if ($date !== false && $date->format($format) === $value) {
                return $date->format('Y-m-d');
            }
        }

        return $value;
    }

    /**
     * An Excel time cell (a fraction of a day, e.g. 0.375) or text like
     * 8:00, 08:00 or 08:00:00 => "08:00"; anything else is left as typed so
     * the time rule reports it.
     */
    private function toTime(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_numeric($value)) {
            // Only the time part: a full date-time cell is days + fraction
            $minutes = (int) round(fmod((float) $value, 1) * 24 * 60) % (24 * 60);

            return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
        }

        if (preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $value, $match)) {
            return sprintf('%02d:%s', (int) $match[1], $match[2]);
        }

        return $value;
    }
}
