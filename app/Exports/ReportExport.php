<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\DefaultValueBinder;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * One report as an Excel sheet (SRS §4.6): right to left, Arabic headings,
 * amounts as whole numbers (new Syrian pounds). Rows to strike through
 * (cancelled payments) and a totals row are marked by their index in $rows.
 *
 * Every text is written as text: a note or a name that starts with "=", "+",
 * "-" or "@" is never turned into a formula when the admin opens the file
 * (formula injection). Numbers stay numbers.
 */
final class ReportExport extends DefaultValueBinder implements FromArray, ShouldAutoSize, WithColumnFormatting, WithCustomValueBinder, WithEvents, WithHeadings, WithStrictNullComparison, WithStyles, WithTitle
{
    /**
     * @param  list<string>  $headings
     * @param  list<list<int|string|null>>  $rows
     * @param  list<int>  $moneyColumns  1-based columns holding amounts.
     * @param  list<int>  $struckRows  0-based indexes in $rows.
     * @param  int|null  $totalRow  0-based index in $rows of the totals row.
     */
    public function __construct(
        private readonly string $title,
        private readonly array $headings,
        private readonly array $rows,
        private readonly array $moneyColumns = [],
        private readonly array $struckRows = [],
        private readonly ?int $totalRow = null,
    ) {}

    public function bindValue(Cell $cell, mixed $value): bool
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    /**
     * @return list<list<int|string|null>>
     */
    public function array(): array
    {
        return $this->rows;
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return $this->headings;
    }

    public function title(): string
    {
        return mb_substr($this->title, 0, 31);
    }

    /**
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        $formats = [];

        foreach ($this->moneyColumns as $column) {
            $formats[Coordinate::stringFromColumnIndex($column)] = '#,##0';
        }

        return $formats;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        // Row 1 is the headings, so $rows[$i] is on sheet row $i + 2.
        $styles = [1 => ['font' => ['bold' => true]]];

        foreach ($this->struckRows as $index) {
            $styles[$index + 2] = ['font' => ['strikethrough' => true, 'color' => ['rgb' => '808080']]];
        }

        if ($this->totalRow !== null) {
            $styles[$this->totalRow + 2] = ['font' => ['bold' => true]];
        }

        return $styles;
    }

    /**
     * @return array<class-string, callable>
     */
    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->getSheet()->getDelegate();
                $sheet->setRightToLeft(true);
                $sheet->freezePane('A2');
            },
        ];
    }
}
