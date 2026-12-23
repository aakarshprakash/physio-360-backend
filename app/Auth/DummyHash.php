<?php

namespace App\Auth;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * A password hash of nothing anyone knows, checked when a sign-in names no account, so an unknown
 * email costs one hash check like a known one and the response time does not reveal which accounts
 * exist. Cached rather than kept in a static: php-fpm forgets statics between requests, and making
 * the hash on every request would cost a second hash and give the difference away again.
 */
final class DummyHash
{
    public static function value(): string
    {
        return Cache::rememberForever('auth:dummy-hash:'.config('hashing.bcrypt.rounds'), fn () => Hash::make(Str::random(40)));
    }
}
