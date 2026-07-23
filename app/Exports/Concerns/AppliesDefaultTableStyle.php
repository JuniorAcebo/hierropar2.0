<?php

namespace App\Exports\Concerns;

use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

trait AppliesDefaultTableStyle
{
    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $this->applyDocumentHeader($event->sheet->getDelegate());
            },
        ];
    }

    public function styles(Worksheet $sheet)
    {
        $highestColumn = $sheet->getHighestColumn();
        $highestRow = $sheet->getHighestRow();
        $headerRow = $this->tableHeaderRow();
        $dataStartRow = $this->dataStartRow();

        if ($highestRow < $headerRow) {
            return [];
        }

        $sheet->getParent()->getDefaultStyle()->getFont()->setName('Arial');
        $sheet->getParent()->getDefaultStyle()->getFont()->setSize(10);

        $this->applyHeaderStyle($sheet, $highestColumn, $headerRow);
        $this->applyBodyStyle($sheet, $highestColumn, $highestRow, $dataStartRow);
        $this->applyColumnFormats($sheet, $highestColumn, $highestRow, $dataStartRow);

        return [];
    }

    protected function applyDocumentHeader(Worksheet $sheet): void
    {
        $palette = $this->getThemePalette();
        $highestColumn = $sheet->getHighestColumn();

        $sheet->mergeCells("A1:{$highestColumn}1");
        $sheet->mergeCells("A2:{$highestColumn}2");
        $sheet->mergeCells("A3:{$highestColumn}3");

        $sheet->setCellValue('A1', 'HIERROPAR  |  Sistema de Gestion de Inventario');
        $sheet->setCellValue('A2', $this->reportTitle());
        $sheet->setCellValue('A3', $this->reportMetaLine());

        $sheet->getStyle("A1:{$highestColumn}1")->applyFromArray([
            'font' => [
                'bold' => true,
                'color' => ['rgb' => 'FFFFFF'],
                'size' => 13,
                'name' => 'Arial',
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => $palette['dark']],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_LEFT,
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
        ]);

        $sheet->getStyle("A2:{$highestColumn}2")->applyFromArray([
            'font' => [
                'bold' => true,
                'color' => ['rgb' => 'FFFFFF'],
                'size' => 15,
                'name' => 'Arial',
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => $palette['main']],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_LEFT,
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
        ]);

        $sheet->getStyle("A3:{$highestColumn}3")->applyFromArray([
            'font' => [
                'bold' => false,
                'color' => ['rgb' => $palette['textDark']],
                'size' => 10,
                'name' => 'Arial',
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => $palette['soft']],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_LEFT,
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
        ]);

        $sheet->getStyle("A1:{$highestColumn}3")->getBorders()->getBottom()->setBorderStyle(Border::BORDER_THIN);
        $sheet->getStyle("A1:{$highestColumn}3")->getBorders()->getBottom()->getColor()->setRGB($palette['border']);
        $sheet->getRowDimension(1)->setRowHeight(24);
        $sheet->getRowDimension(2)->setRowHeight(28);
        $sheet->getRowDimension(3)->setRowHeight(22);
    }

    protected function applyHeaderStyle(Worksheet $sheet, string $highestColumn, int $headerRow): void
    {
        $palette = $this->getThemePalette();

        $sheet->getStyle("A{$headerRow}:{$highestColumn}{$headerRow}")->applyFromArray([
            'font' => [
                'bold' => true,
                'color' => ['rgb' => 'FFFFFF'],
                'size' => 10,
                'name' => 'Arial',
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => $palette['header']],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
                'wrapText' => true,
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => $palette['border']],
                ],
            ],
        ]);

        $sheet->getRowDimension($headerRow)->setRowHeight(26);
    }

    protected function applyBodyStyle(Worksheet $sheet, string $highestColumn, int $highestRow, int $dataStartRow): void
    {
        $palette = $this->getThemePalette();

        if ($highestRow < $dataStartRow) {
            return;
        }

        $sheet->getStyle("A{$dataStartRow}:{$highestColumn}{$highestRow}")->applyFromArray([
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => $palette['borderSoft']],
                ],
            ],
            'alignment' => [
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
            'font' => [
                'name' => 'Arial',
                'size' => 10,
            ],
        ]);

        for ($row = $dataStartRow; $row <= $highestRow; $row++) {
            $sheet->getRowDimension($row)->setRowHeight(21);

            if (($row - $dataStartRow) % 2 === 0) {
                $sheet->getStyle("A{$row}:{$highestColumn}{$row}")->getFill()->applyFromArray([
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => $palette['rowSoft']],
                ]);
            }
        }
    }

    protected function applyColumnFormats(Worksheet $sheet, string $highestColumn, int $highestRow, int $dataStartRow): void
    {
        if ($highestRow < $dataStartRow) {
            return;
        }

        $headings = method_exists($this, 'headings') ? $this->headings() : [];

        foreach ($headings as $index => $heading) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($index + 1);
            $normalizedHeading = strtolower(trim((string) $heading));

            if (str_contains($normalizedHeading, 'precio') || str_contains($normalizedHeading, 'costo') || str_contains($normalizedHeading, 'total') || str_contains($normalizedHeading, 'monto')) {
                $sheet->getStyle("{$colLetter}{$dataStartRow}:{$colLetter}{$highestRow}")
                    ->getNumberFormat()
                    ->setFormatCode('[$Bs-40A] #,##0.00');

                $sheet->getStyle("{$colLetter}{$dataStartRow}:{$colLetter}{$highestRow}")
                    ->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            } elseif (
                str_contains($normalizedHeading, 'stock') ||
                $normalizedHeading === 'id' ||
                $normalizedHeading === 'estado'
            ) {
                $sheet->getStyle("{$colLetter}{$dataStartRow}:{$colLetter}{$highestRow}")
                    ->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_CENTER);
            }
        }
    }

    protected function tableHeaderRow(): int
    {
        return 4;
    }

    protected function dataStartRow(): int
    {
        return 5;
    }

    protected function reportTitle(): string
    {
        return 'Reporte';
    }

    protected function reportMetaLine(): string
    {
        $date = method_exists($this, 'reportDate') ? $this->reportDate() : now()->format('d/m/Y H:i');
        $count = method_exists($this, 'reportCount') ? $this->reportCount() : 0;

        return 'Generado: ' . $date . '   |   Registros: ' . $count;
    }

    protected function getThemePalette(): array
    {
        $theme = 'default';

        if (method_exists($this, 'reportTheme')) {
            $theme = (string) $this->reportTheme();
        }

        $themes = [
            'producto' => [
                'header' => '1E40AF',
                'main' => '2563EB',
                'dark' => '1E3A8A',
                'soft' => 'DBEAFE',
                'rowSoft' => 'EFF6FF',
                'border' => '1D4ED8',
                'borderSoft' => 'BFDBFE',
                'textDark' => '0F172A',
            ],
            'venta' => [
                'header' => '166534',
                'main' => '16A34A',
                'dark' => '14532D',
                'soft' => 'DCFCE7',
                'rowSoft' => 'F0FDF4',
                'border' => '15803D',
                'borderSoft' => 'BBF7D0',
                'textDark' => '052E16',
            ],
            'traslado' => [
                'header' => 'C2410C',
                'main' => 'EA580C',
                'dark' => '9A3412',
                'soft' => 'FFEDD5',
                'rowSoft' => 'FFF7ED',
                'border' => 'EA580C',
                'borderSoft' => 'FED7AA',
                'textDark' => '431407',
            ],
            'compra' => [
                'header' => '6D28D9',
                'main' => '7C3AED',
                'dark' => '4C1D95',
                'soft' => 'EDE9FE',
                'rowSoft' => 'F5F3FF',
                'border' => '7C3AED',
                'borderSoft' => 'DDD6FE',
                'textDark' => '2E1065',
            ],
            'cliente' => [
                'header' => '0F766E',
                'main' => '14B8A6',
                'dark' => '115E59',
                'soft' => 'CCFBF1',
                'rowSoft' => 'F0FDFA',
                'border' => '0F766E',
                'borderSoft' => '99F6E4',
                'textDark' => '042F2E',
            ],
            'default' => [
                'header' => '334155',
                'main' => '475569',
                'dark' => '1F2937',
                'soft' => 'E2E8F0',
                'rowSoft' => 'F8FAFC',
                'border' => '64748B',
                'borderSoft' => 'E2E8F0',
                'textDark' => '111827',
            ],
        ];

        return $themes[$theme] ?? $themes['default'];
    }
}
