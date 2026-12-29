<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An address that asked for no more marketing e-mail. Agreeing again (newsletter, checkout box) removes it. */
class EmailOptout extends Model
{
    protected $fillable = ['email'];

    public static function has(?string $email): bool
    {
        return filled($email) && static::query()->where('email', mb_strtolower(trim($email)))->exists();
    }

    public static function add(string $email): void
    {
        static::query()->firstOrCreate(['email' => mb_strtolower(trim($email))]);
    }

    public static function forget(string $email): void
    {
        static::query()->where('email', mb_strtolower(trim($email)))->delete();
    }
}
