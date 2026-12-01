<?php

namespace App\Models\Tenants;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * @mixin IdeHelperSetting
 */
class Setting extends Model
{
    use HasFactory;

    protected $fillable = ['key', 'value'];

    protected static array $memo = [];

    public static function get($key, $default = null)
    {
        if (array_key_exists($key, self::$memo)) {
            return self::$memo[$key] ?? $default;
        }

        $cacheKey = 'setting_'.$key;
        if (Cache::has($cacheKey)) {
            $cached = Cache::get($cacheKey);
            self::$memo[$key] = $cached;

            return $cached ?? $default;
        }

        $setting = self::where('key', $key)->first();
        $result = $setting ? $setting->value : null;

        Cache::put($cacheKey, $result, now()->addMinutes(3 * 60));
        self::$memo[$key] = $result;

        return $result ?? $default;
    }

    public static function set($key, $value)
    {
        // Update the value in the database
        self::updateOrCreate(
            ['key' => $key],
            ['value' => $value]
        );

        // Update the value in cache & in-memory memo
        $cacheKey = 'setting_'.$key;
        Cache::put($cacheKey, $value, now()->addMinutes(3 * 60));
        self::$memo[$key] = $value;
    }
}
