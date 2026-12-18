<?php

namespace App\Support;

use App\Models\User;

class TicketReportAccess
{
    public static function authorizeCompany(User $user, ?int $companyId): void
    {
        abort_unless(
            $user->is_admin || ($user->is_company_admin
                && $companyId !== null
                && $user->companies()->whereKey($companyId)->exists()),
            403,
            'Non hai accesso ai report di questa azienda.'
        );
    }
}
