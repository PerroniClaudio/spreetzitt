<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Fill;

class TicketTypesExportCompany implements FromCollection, WithHeadings, WithEvents
{
    protected $ticketTypes;

    public function __construct(Collection $ticketTypes)
    {
        $this->ticketTypes = $ticketTypes;
    }

    /**
     * @return \Illuminate\Support\Collection
     */
    public function collection()
    {
        // Map the ticket types into a simple collection of rows
        $rows = $this->ticketTypes->map(function ($tt) {
            return collect([
                'id' => $tt['id'] ?? $tt->id,
                'name' => $tt['name'] ?? '',
                'description' => $tt['description'] ?? '',
                'categoria' => isset($tt['category']) && is_array($tt['category']) ? ($tt['category']['name'] ?? '') : (isset($tt->category) ? ($tt->category->name ?? '') : ''),
                'brand' => isset($tt['brand']) && is_array($tt['brand']) ? ($tt['brand']['name'] ?? '') : (isset($tt->brand) ? ($tt->brand->name ?? '') : ''),
                'default_priority' => $tt['default_priority'] ?? $tt->default_priority ?? '',
                'default_sla_take' => $tt['default_sla_take'] ?? $tt->default_sla_take ?? '',
                'default_sla_solve' => $tt['default_sla_solve'] ?? $tt->default_sla_solve ?? '',
                'expected_processing_time' => $tt['expected_processing_time'] ?? $tt->expected_processing_time ?? '',
                'expected_is_billable' => isset($tt['expected_is_billable']) ? ($tt['expected_is_billable'] ? 'Si' : 'No') : (isset($tt->expected_is_billable) ? ($tt->expected_is_billable ? 'Si' : 'No') : ''),
                'is_massive_enabled' => isset($tt['is_massive_enabled']) ? ($tt['is_massive_enabled'] ? 'Si' : 'No') : (isset($tt->is_massive_enabled) ? ($tt->is_massive_enabled ? 'Si' : 'No') : ''),
                'is_custom_group_exclusive' => isset($tt['is_custom_group_exclusive']) ? ($tt['is_custom_group_exclusive'] ? 'Si' : 'No') : (isset($tt->is_custom_group_exclusive) ? ($tt->is_custom_group_exclusive ? 'Si' : 'No') : ''),
                'is_master' => isset($tt['is_master']) ? ($tt['is_master'] ? 'Si' : 'No') : (isset($tt->is_master) ? ($tt->is_master ? 'Si' : 'No') : ''),
                'warning' => $tt['warning'] ?? $tt->warning ?? '',
                'it_referer_limited' => isset($tt['it_referer_limited']) ? ($tt['it_referer_limited'] ? 'Si' : 'No') : (isset($tt->it_referer_limited) ? ($tt->it_referer_limited ? 'Si' : 'No') : ''),
                'is_deleted' => data_get($tt, 'is_deleted') ? 'Sì' : 'No',
            ]);
        });

        return new Collection($rows->values()->all());
    }

    public function headings(): array
    {
        return [
            'ID',
            'Nome',
            'Descrizione',
            'Categoria',
            'Brand',
            'Priorità predefinita',
            'SLA presa in carico predefinita',
            'SLA risoluzione predefinita',
            'Tempo di lavorazione previsto',
            'Fatturabile previsto',
            'Massivo abilitato',
            'Gruppo custom esclusivo',
            'È master',
            'Warning',
            'Limitato a Referente IT',
            'Eliminato',
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $lastColumn = Coordinate::stringFromColumnIndex(count($this->headings()));
                foreach ($this->ticketTypes->values() as $index => $ticketType) {
                    if (data_get($ticketType, 'is_deleted')) {
                        $row = $index + 2;
                        $event->sheet->getDelegate()->getStyle("A{$row}:{$lastColumn}{$row}")
                            ->getFill()->setFillType(Fill::FILL_SOLID)
                            ->getStartColor()->setARGB('FFFFCCCC');
                    }
                }
            },
        ];
    }
}
