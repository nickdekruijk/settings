<?php

namespace NickDeKruijk\Settings;

use Illuminate\Database\Eloquent\Model;
use NickDeKruijk\Admin\Classes\AdminConfig;

class Setting extends Model
{
    // On created and updated trigger SettingSaved to update cache
    protected $dispatchesEvents = [
        'created' => SettingSaved::class,
        'updated' => SettingSaved::class,
        'deleted' => SettingSaved::class,
    ];

    /**
     * This method allows the model to be managed with the nickdekruijk/admin 2.0 package.
     *
     * @return AdminConfig
     */
    public function getAdminConfig()
    {
        return new AdminConfig([
            'slug' => 'settings',
            'icon' => 'fa-solid fa-gears',
            'component' => 'admin.crud',
            'title' => 'Settings',
        ]);
    }

    /**
     * Set multiple Setting from an array
     *
     * @return Setting
     */
    public static function set(array $keys)
    {
        foreach ($keys as $key => $value) {
            if (is_array($value)) {
                Setting::set_save($key, $value['value'], $value['description']);
            } else {
                Setting::set_save($key, $value);
            }
        }
    }

    /**
     * Set a Setting value and optional description
     *
     * @return Setting
     */
    private static function set_save($key, $value, $description = null)
    {
        $setting = Setting::where('key', $key);
        if ($setting->count() == 0) {
            // It doesn't exist yet, create it
            $setting = new Setting;
            $setting->key = $key;
            $setting->value = $value;
            $setting->description = $description;
        } else {
            // Fetch the first and update value
            $setting = $setting->first();
            $setting->value = $value;
            if ($description) {
                $setting->description = $description;
            }
        }
        $setting->save();
        return $setting;
    }

    /**
     * The cache key of the one entry that holds every setting.
     *
     * The "*" keeps it apart from the per-key entries of older versions, which a
     * setting called "all" would otherwise have used.
     *
     * @return string
     */
    private static function cacheKey()
    {
        return config('settings.cache_prefix', 'setting_') . '*';
    }

    /**
     * The cache repository every read, write and forget goes through.
     *
     * On Laravel 12.9 and later this is the memoized repository, so the entry is
     * read from the cache store once per request and once per queued job, however
     * many settings a page reads. Laravel empties the memo between requests and
     * jobs. Writes and forgets go through the same repository, so the memo is
     * never stale within a request either.
     *
     * @return \Illuminate\Contracts\Cache\Repository
     */
    private static function repository()
    {
        $cache = cache();

        return method_exists($cache, 'memo') ? $cache->memo() : $cache->store();
    }

    /**
     * Every raw setting value, keyed by setting key, from the cache or the database.
     *
     * A cache miss costs one query for all settings. A key that isn't in the
     * database is simply absent from the array, so its default costs no query.
     *
     * @return array<string, mixed>
     */
    private static function values()
    {
        $cached = self::repository()->get(self::cacheKey());
        if (is_array($cached) && isset($cached['values']) && is_array($cached['values'])) {
            return $cached['values'];
        }

        $values = static::query()->pluck('value', 'key')->all();
        self::put($values);

        return $values;
    }

    /**
     * Store every raw setting value in the cache as one entry.
     *
     * @param  array<string, mixed>  $values
     * @return void
     */
    private static function put(array $values)
    {
        self::repository()->put(self::cacheKey(), ['values' => $values], now()->addMinutes(config('settings.cache_expires', 60)));
    }

    /**
     * Store a raw Setting value in the cache, or forget it when $value is null.
     *
     * Passing null has always been the way to invalidate a setting, so it keeps
     * doing that. Use forget() directly if you want to be explicit about it.
     *
     * @return void
     */
    public static function cache($key, $value)
    {
        if ($value === null) {
            self::forget($key);
            return;
        }

        $values = self::values();
        $values[$key] = $value;
        self::put($values);
    }

    /**
     * Drop the cached settings so the next read fetches them from the database again.
     *
     * All settings share one cache entry, so this forgets that entry, whichever
     * key is given. The key is kept for the callers that pass one.
     *
     * @return void
     */
    public static function forget($key = null)
    {
        self::repository()->forget(self::cacheKey());
    }

    /**
     * The name under which a setting is stored: the key itself, or else the same key in
     * another case.
     *
     * MySQL compares keys without looking at case, so setting('contact') has always found
     * a setting stored as "Contact" there. The lookup in the cached array has to as well.
     *
     * @param  array<string, mixed>  $values
     * @return int|string
     */
    private static function matchKey(array $values, $key)
    {
        $key = (string) $key;
        if (array_key_exists($key, $values)) {
            return $key;
        }

        $lower = mb_strtolower($key);
        foreach (array_keys($values) as $name) {
            if (mb_strtolower((string) $name) === $lower) {
                return $name;
            }
        }

        return $key;
    }

    /**
     * Split a raw setting value into seperate lines and key values.
     *
     * @return array
     */
    private static function explodeValue($value, $keySeperator)
    {
        $array = [];
        foreach (array_map('trim', explode(chr(10), trim((string) $value))) as $val) {
            $line = array_map('trim', explode($keySeperator, $val, 2));
            if (isset($line[1])) {
                $array[$line[0]] = $line[1];
            } else {
                $array[] = $line[0];
            }
        }
        return $array;
    }

    /**
     * Get a Setting value from cache or database
     *
     * Only the raw database values are cached, never the array form. Both
     * setting('x') and setting_array('x') read the same entry and each applies
     * its own $default and $keySeperator afterwards, so neither can hand the
     * other the wrong type.
     *
     * @return mixed
     */
    public static function get($key, $default = null, $keySeperator = false)
    {
        // This static takes the place of Eloquent's get(), which PHP lets code reach on
        // an instance: $setting->get(['id', 'key']), as an admin panel listing the
        // settings does. A list of columns is never a setting key, so hand it to a query.
        if (is_array($key)) {
            return static::query()->get($key);
        }

        $values = self::values();
        $value = $values[self::matchKey($values, $key)] ?? null;

        // Use the default value if the setting isn't present in the database
        $value = $value ?? $default;

        // If $keySeperator parameter is set return an array instead of the raw value
        if ($keySeperator) {
            return self::explodeValue($value, $keySeperator);
        }

        return $value;
    }
}
