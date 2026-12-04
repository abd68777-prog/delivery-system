<?php

namespace App\Exports;

use App\Services\ReportService;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Builds the Excel sheet of each report from the same ReportService data as
 * the JSON report, so the file always matches the screen for the same
 * filters. Times are written in the office time zone (Excel has none).
 */
final class ReportSheets
{
    public const TYPES = ['orders', 'cancellations', 'absences', 'payments'];

    public function __construct(private readonly ReportService $reports) {}

    public function make(string $type, ?string $from, ?string $to, ?int $captainId): ReportExport
    {
        return match ($type) {
            'orders' => $this->orders($from, $to, $captainId),
            'cancellations' => $this->cancellations($from, $to),
            'absences' => $this->absences($from, $to, $captainId),
            'payments' => $this->payments($from, $to, $captainId),
            default => throw new InvalidArgumentException("Unknown report [{$type}]."),
        };
    }

    private function orders(?string $from, ?string $to, ?int $captainId): ReportExport
    {
        $report = $this->reports->orders($from, $to, $captainId);

        $rows = array_map(fn (array $row) => [
            $row['captain']['name'],
            $row['captain']['mobile'],
            $row['orders_count'],
            $row['fees_total'],
            $row['office_share_total'],
        ], $report['rows']);

        $rows[] = [__('reports.total'), null, $report['totals']['orders_count'], $report['totals']['fees_total'], $report['totals']['office_share_total']];

        return $this->sheet('orders', $rows, moneyColumns: [4, 5], totalRow: count($rows) - 1);
    }

    private function cancellations(?string $from, ?string $to): ReportExport
    {
        $report = $this->reports->cancellations($from, $to);

        $rows = array_map(fn (array $row) => [
            $row['cancel_reason']->text,
            $row['cancel_reason']->is_active ? __('reports.yes') : __('reports.no'),
            $row['count'],
        ], $report['rows']);

        $rows[] = [__('reports.total'), null, $report['total']];

        return $this->sheet('cancellations', $rows, totalRow: count($rows) - 1);
    }

    private function absences(?string $from, ?string $to, ?int $captainId): ReportExport
    {
        $rows = [];

        foreach ($this->reports->absences($from, $to, $captainId) as $group) {
            foreach ($group['absences'] as $absence) {
                $rows[] = [
                    $group['captain']->name,
                    $group['captain']->mobile,
                    $absence->work_day->toDateString(),
                    $absence->note,
                    $absence->recordedBy->name,
                    $this->time($absence->created_at),
                    $this->time($absence->returned_at),
                ];
            }
        }

        $rows[] = [__('reports.total'), null, count($rows)];

        return $this->sheet('absences', $rows, totalRow: count($rows) - 1);
    }

    private function payments(?string $from, ?string $to, ?int $captainId): ReportExport
    {
        $report = $this->reports->payments($from, $to, $captainId);
        $rows = [];
        $struck = [];

        foreach ($report['rows']->values() as $index => $payment) {
            if ($payment->is_cancelled) {
                $struck[] = $index;
            }

            $rows[] = [
                $payment->id,
                $payment->captain?->name,
                $payment->amount,
                $payment->receivedBy?->name,
                $payment->note,
                $this->time($payment->created_at),
                (int) $payment->locked_orders_count,
                $payment->is_cancelled ? __('reports.payment_cancelled') : __('reports.payment_active'),
                $payment->cancel_reason,
                $payment->cancelledBy?->name,
                $this->time($payment->cancelled_at),
            ];
        }

        $rows[] = [__('reports.total_active'), null, $report['total_active']];

        return $this->sheet('payments', $rows, moneyColumns: [3], struckRows: $struck, totalRow: count($rows) - 1);
    }

    /**
     * @param  list<list<int|string|null>>  $rows
     * @param  list<int>  $moneyColumns
     * @param  list<int>  $struckRows
     */
    private function sheet(string $type, array $rows, array $moneyColumns = [], array $struckRows = [], ?int $totalRow = null): ReportExport
    {
        $headings = __("reports.columns.{$type}");

        if (! is_array($headings)) {
            throw new InvalidArgumentException("No column headings for the report [{$type}] in lang/ar/reports.php.");
        }

        return new ReportExport(__("reports.titles.{$type}"), array_values(array_map(strval(...), $headings)), $rows, $moneyColumns, $struckRows, $totalRow);
    }

    private function time(?CarbonInterface $moment): ?string
    {
        return $moment?->copy()->setTimezone(config('app.timezone'))->format('Y-m-d H:i');
    }
}
