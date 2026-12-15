<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** SYSNAC's own settings (not a clinic's), such as where clinics send payments. */
class PlatformSetting extends Model
{
    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['value' => 'array'];
    }

    public static function get(string $key, array $default = []): array
    {
        return static::query()->find($key)?->value ?? $default;
    }

    public static function put(string $key, array $value): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => $value]);
    }
}
