<?php

namespace App\Reports;

use App\Models\Tenant;
use App\Services\Pdf\PdfRenderer;
use App\Tenancy\TenantContext;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One table, downloadable as CSV, Excel (xlsx) or PDF.
 * Rows may be lazy; they are consumed inside the tenant context.
 */
class TabularExport
{
    public const FORMATS = ['csv', 'xlsx', 'pdf'];

    /** PDFs are for reading and printing; longer lists belong in Excel. */
    private const PDF_ROW_LIMIT = 1500;

    /**
     * @param  list<string>  $header
     * @param  iterable<array<int, mixed>>  $rows
     * @param  list<int>  $numeric  column indexes aligned right (and written as numbers in Excel)
     * @param  array<string, string>  $summary  headline figures shown above the PDF table
     * @param  list<mixed>|null  $totals  a final totals row
     */
    public function __construct(
        private readonly Tenant $tenant,
        private readonly string $basename,
        private readonly string $title,
        private readonly array $header,
        private readonly iterable $rows,
        private readonly array $numeric = [],
        private readonly ?string $subtitle = null,
        private readonly array $summary = [],
        private readonly ?array $totals = null,
    ) {}

    public function download(string $format): Response
    {
        return match ($format) {
            'xlsx' => $this->xlsx(),
            'pdf' => $this->pdf(),
            default => $this->csv(),
        };
    }

    private function csv(): StreamedResponse
    {
        return response()->streamDownload(function () {
            $this->inTenant(function () {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel opens Arabic/Indic text correctly
                fputcsv($out, $this->header, escape: '');
                foreach ($this->allRows() as $row) {
                    fputcsv($out, array_map(self::neutralise(...), $row), escape: '');
                }
                fclose($out);
            });
        }, $this->basename.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private']);
    }

    private function xlsx(): StreamedResponse
    {
        return response()->streamDownload(function () {
            $this->inTenant(function () {
                $writer = new Writer;
                $writer->openToFile('php://output');
                $writer->getCurrentSheet()->setName(mb_substr($this->title, 0, 31));
                $writer->addRow(Row::fromValues($this->header, (new Style)->setFontBold()));
                foreach ($this->allRows() as $row) {
                    $writer->addRow(new Row(array_map(fn ($v, $i) => $this->cell($v, $i), $row, array_keys($row))));
                }
                $writer->close();
            });
        }, $this->basename.'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function pdf(): Response
    {
        $rows = [];
        $truncated = false;
        $this->inTenant(function () use (&$rows, &$truncated) {
            foreach ($this->allRows() as $row) {
                if (count($rows) >= self::PDF_ROW_LIMIT) {
                    $truncated = true;
                    break;
                }
                $rows[] = array_values($row);
            }
        });

        $content = app(PdfRenderer::class)->render('pdf.report', [
            'title' => $this->title,
            'subtitle' => $this->subtitle,
            'header' => $this->header,
            'rows' => $rows,
            'numeric' => $this->numeric,
            'summary' => $this->summary,
            'totals' => $this->totals,
            'truncated' => $truncated,
            'tenant' => $this->tenant,
            'branch' => null,
            'generatedAt' => now($this->tenant->timezone)->format('d M Y H:i'),
        ], 'en', count($this->header) > 7 ? 'A4-L' : 'A4');

        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$this->basename.'.pdf"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** @return iterable<array<int, mixed>> */
    private function allRows(): iterable
    {
        yield from $this->rows;
        if ($this->totals !== null) {
            yield $this->totals;
        }
    }

    private function cell(mixed $value, int $index): Cell
    {
        if (in_array($index, $this->numeric, true) && is_string($value) && preg_match('/^-?\d+(\.\d+)?$/', $value)) {
            return Cell::fromValue(str_contains($value, '.') ? (float) $value : (int) $value);
        }

        // Always a text cell: OpenSpout would turn "=..." into a live formula.
        return is_string($value) ? new StringCell($value, null) : Cell::fromValue($value);
    }

    /** Spreadsheet formula injection: a leading =, +, -, @ makes a cell a formula. */
    private static function neutralise(mixed $value): mixed
    {
        if (! is_string($value) || preg_match('/^-?\d+(\.\d+)?$/', $value)) {
            return $value;
        }

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }

    private function inTenant(\Closure $callback): void
    {
        app(TenantContext::class)->run($this->tenant, fn () => $callback());
    }
}
