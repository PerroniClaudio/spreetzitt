<?php

use App\Models\Company;
use App\Models\TicketType;
use App\Models\TicketTypeCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use Tests\TestCase;

uses(TestCase::class, DatabaseTransactions::class);

it('exports active and deleted company ticket types and highlights deleted rows', function () {
    $company = Company::factory()->create();
    $category = TicketTypeCategory::factory()->create();
    $attributes = ['company_id' => $company->id, 'ticket_type_category_id' => $category->id];
    $active = TicketType::factory()->create([...$attributes, 'name' => 'Tipo attivo', 'is_deleted' => false]);
    $deleted = TicketType::factory()->create([...$attributes, 'name' => 'Tipo eliminato', 'is_deleted' => true]);
    $other = TicketType::factory()->create([...$attributes, 'company_id' => Company::factory()->create()->id]);
    Sanctum::actingAs(User::factory()->create(['is_admin' => true, 'password' => \Illuminate\Support\Facades\Hash::make('password')]));

    $response = $this->get("/api/companies/{$company->id}/ticket-types/export")->assertOk();
    $sheet = IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet();
    $rows = $sheet->toArray();
    expect($rows[0][15])->toBe('Eliminato');
    $rowsById = collect($rows)->skip(1)->keyBy(fn ($row) => $row[0]);
    expect($rowsById->keys()->all())->toEqualCanonicalizing([$active->id, $deleted->id])
        ->and($rowsById[$active->id][15])->toBe('No')
        ->and($rowsById[$deleted->id][15])->toBe('Sì')
        ->and($rowsById->has($other->id))->toBeFalse();

    foreach (range(2, $sheet->getHighestRow()) as $row) {
        $isDeleted = (int) $sheet->getCell("A{$row}")->getValue() === $deleted->id;
        foreach (['A', 'P'] as $column) {
            $fill = $sheet->getStyle("{$column}{$row}")->getFill();
            expect($fill->getFillType() === Fill::FILL_SOLID)->toBe($isDeleted);
            if ($isDeleted) {
                expect($fill->getStartColor()->getARGB())->toBe('FFFFCCCC');
            }
        }
    }
});
