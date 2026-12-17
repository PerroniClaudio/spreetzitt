<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class RejectedCause
{
    public const NAME = 'Rifiutato';

    public static function matches(?string $name): bool
    {
        return mb_strtolower(trim($name ?? '')) === mb_strtolower(self::NAME);
    }

    public static function query(string $model)
    {
        return $model::withTrashed()->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(self::NAME)]);
    }

    public static function resolve(string $model): Model
    {
        $cause = static::query($model)->orderByRaw('CASE WHEN deleted_at IS NULL THEN 0 ELSE 1 END')->orderBy('id')->first();
        if ($cause) {
            if ($cause->trashed()) {
                $cause->restore();
            }

            return $cause;
        }

        try {
            return DB::transaction(fn () => $model::create(['name' => self::NAME]));
        } catch (UniqueConstraintViolationException $exception) {
            $cause = static::query($model)->useWritePdo()->lockForUpdate()->first();
            if (! $cause) {
                throw $exception;
            }
            if ($cause->trashed()) {
                $cause->restore();
            }

            return $cause;
        }
    }
}
