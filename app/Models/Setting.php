<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Setting extends Model
{
    protected $primaryKey = 'key';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'key',
        'value',
    ];

    protected static function booted(): void
    {
        static::saved(function (self $setting) {
            Cache::forget('setting:' . $setting->key);
        });

        static::deleted(function (self $setting) {
            Cache::forget('setting:' . $setting->key);
        });
    }

    public static function getValue(string $key, mixed $default = null): mixed
    {
        $cached = Cache::rememberForever('setting:' . $key, function () use ($key) {
            return static::where('key', $key)->value('value');
        });

        return $cached ?? $default;
    }

    public static function setValue(string $key, mixed $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => (string) $value]);
    }
}