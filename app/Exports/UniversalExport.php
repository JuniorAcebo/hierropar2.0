<?php

namespace App\Exports;

use App\Exports\Concerns\AppliesDefaultTableStyle;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomStartCell;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class UniversalExport implements FromCollection, WithHeadings, WithMapping, ShouldAutoSize, WithCustomStartCell, WithEvents
{
    use AppliesDefaultTableStyle;

    protected $collection;
    protected $headings;
    protected $mapping;
    protected $theme;
    protected $title;

    public function __construct(Collection $collection, array $headings, array $mapping, string $theme = 'default', string $title = 'Reporte')
    {
        $this->collection = $collection;
        $this->headings = $headings;
        $this->mapping = $mapping;
        $this->theme = $theme;
        $this->title = $title;
    }

    public function collection()
    {
        return $this->collection;
    }

    public function headings(): array
    {
        return $this->headings;
    }

    public function map($item): array
    {
        $row = [];

        foreach ($this->mapping as $field) {
            if (is_callable($field)) {
                $row[] = $field($item);
            } else {
                $row[] = data_get($item, $field) ?? 'N/A';
            }
        }

        return $row;
    }

    public function startCell(): string
    {
        return 'A4';
    }

    public function reportTheme(): string
    {
        return $this->theme ?: 'default';
    }

    public function reportTitle(): string
    {
        return $this->title ?: 'Reporte';
    }

    public function reportCount(): int
    {
        return is_countable($this->collection) ? count($this->collection) : 0;
    }
}
