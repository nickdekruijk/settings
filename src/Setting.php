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
     * Build the cache key for a setting key.
     *
     * @return string
     */
    private static function cacheKey($key)
    {
        return config('settings.cache_prefix', 'setting_') . $key;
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
        self::store($key, $value);
    }

    /**
     * Store a raw Setting value in the cache, null included.
     *
     * The value is wrapped in an array so a legitimately falsy setting ("0", "",
     * null for a setting that doesn't exist) is still a cache hit instead of
     * hitting the database on every request.
     *
     * @return void
     */
    private static function store($key, $value)
    {
        cache([self::cacheKey($key) => ['value' => $value]], now()->addMinutes(config('settings.cache_expires', 60)));
    }

    /**
     * Fetch every setting with one query and cache the ones that aren't cached yet.
     *
     * An entry that is already cached is left alone, so warming never overwrites a
     * value stored with Setting::cache().
     *
     * @return array<string, mixed>
     */
    private static function warmCache()
    {
        $values = static::query()->pluck('value', 'key')->all();
        if (!$values) {
            return $values;
        }

        $cached = cache()->many(array_map(fn ($key) => self::cacheKey($key), array_keys($values)));
        $missing = [];
        foreach ($values as $key => $value) {
            $entry = $cached[self::cacheKey($key)] ?? null;
            if (!is_array($entry) || !array_key_exists('value', $entry)) {
                $missing[self::cacheKey($key)] = ['value' => $value];
            }
        }
        if ($missing) {
            cache()->putMany($missing, now()->addMinutes(config('settings.cache_expires', 60)));
        }

        return $values;
    }

    /**
     * Remove a Setting from the cache so the next read hits the database again.
     *
     * @return void
     */
    public static function forget($key)
    {
        cache()->forget(self::cacheKey($key));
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
     * Only the raw database value is cached, never the array form. Both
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

        $cached = cache(self::cacheKey($key));

        if (is_array($cached) && array_key_exists('value', $cached)) {
            // Cache hit, use the raw value as stored
            $value = $cached['value'];
        } else {
            // Not in cache yet. Settings usually go cold together (a flushed or expired
            // cache), and a page reads several of them, so warm them all with one query
            // instead of one query per key.
            $values = self::warmCache();
            $value = $values[$key] ?? null;
            if (!array_key_exists($key, $values)) {
                // Cache the missing setting too, so its default doesn't cost a query
                self::store($key, null);
            }
        }

        // Use the default value if the setting isn't present in the database
        $value = $value ?? $default;

        // If $keySeperator parameter is set return an array instead of the raw value
        if ($keySeperator) {
            return self::explodeValue($value, $keySeperator);
        }

        return $value;
    }
}
