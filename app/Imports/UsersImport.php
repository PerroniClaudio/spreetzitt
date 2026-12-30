<?php

namespace App\Imports;

use App\Models\ActivationToken;
use App\Models\Company;
use App\Models\User;
use App\Models\UserImport;
use App\Services\Email\TrackedEmail;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\ToModel;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class UsersImport implements ToModel, WithMultipleSheets
{
    // TEMPLATE IMPORT:
    // "Nome",
    // "Cognome",
    // "Email",
    // "Abilitazione (UTENTE/AMMINISTRATORE)",
    // "ID Azienda"

    /**
     * @var array<int, int>
     */
    private array $allowedCompanyIds;

    public int $createdCount = 0;

    public int $skippedCount = 0;

    public function __construct(User $authUser, private ?UserImport $batch = null)
    {
        $this->allowedCompanyIds = $authUser->is_admin
            ? Company::query()->pluck('id')->all()
            : [$authUser->selectedCompany()?->id];
    }

    /**
     * @return array<int, self>
     */
    public function sheets(): array
    {
        return [0 => $this];
    }

    /**
     * @return \Illuminate\Database\Eloquent\Model|null
     */
    public function model(array $row)
    {
        if ($this->isEmptyRow($row) || $this->isHeaderRow($row)) {
            return null;
        }

        $companyId = $this->extractId($row[4] ?? null);
        if ($companyId === null || ! in_array($companyId, $this->allowedCompanyIds, true)) {
            throw new \Exception('ID Azienda non autorizzato nel file di importazione.');
        }

        $email = trim((string) ($row[2] ?? ''));
        if ($email === '' || strlen($email) > 254) {
            throw new \InvalidArgumentException('Indirizzo email mancante o troppo lungo nel file di importazione.');
        }

        $isPresent = User::where('email', $email)->first();

        if ($isPresent) {
            $this->skippedCount++;

            return null;
        }

        $newUser = User::create([
            'name' => $row[0],
            'surname' => $row[1],
            'email' => $email,
            'is_company_admin' => strtolower($row[3]) == 'amministratore',
            // 'company_id' => $row[4],
            'phone' => $row[5] ?? null,
            'city' => $row[6] ?? null,
            'zip_code' => $row[7] ?? null,
            'address' => $row[8] ?? null,
            'password' => Hash::make(Str::password()),
        ]);

        if (Company::whereKey($companyId)->exists()) {
            $newUser->companies()->attach($companyId);
        }

        $token = ActivationToken::create([
            'token' => Str::random(48),
            'uid' => $newUser->id,
        ]);

        TrackedEmail::invitation($newUser, $token, $companyId, $this->batch?->id, $this->batch?->actor_id);
        $this->createdCount++;

        return null;
    }

    private function extractId(mixed $value): ?int
    {
        if (is_numeric($value) && (float) $value === floor((float) $value)) {
            return (int) $value;
        }

        if (is_string($value) && preg_match('/^\s*(\d+)\s*-/', $value, $matches)) {
            return (int) $matches[1];
        }

        return null;
    }

    /**
     * @param  array<int, mixed>  $row
     */
    private function isEmptyRow(array $row): bool
    {
        return collect($row)->every(fn (mixed $value): bool => $value === null || trim((string) $value) === '');
    }

    /**
     * @param  array<int, mixed>  $row
     */
    private function isHeaderRow(array $row): bool
    {
        return mb_strtolower(trim((string) ($row[2] ?? ''))) === 'email *';
    }
}
