<?php

namespace NickDeKruijk\Settings\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NickDeKruijk\Settings\Setting;

class SettingCacheTest extends TestCase
{
    /**
     * The raw value and the array form must not overwrite each other in the
     * cache, whichever one is read first.
     */
    public function test_string_first_then_array()
    {
        Setting::set(['x' => "a:1\nb:2"]);

        $this->assertIsString(setting('x'));
        $this->assertIsArray(setting_array('x'));
        $this->assertSame(['a' => '1', 'b' => '2'], setting_array('x'));
    }

    public function test_array_first_then_string()
    {
        Setting::set(['x' => "a:1\nb:2"]);

        $this->assertIsArray(setting_array('x'));
        $this->assertIsString(setting('x'));
        $this->assertSame("a:1\nb:2", setting('x'));
    }

    /**
     * A different seperator on the same key must split on that seperator, not
     * return whatever a previous call happened to cache.
     */
    public function test_different_seperators_on_the_same_key()
    {
        Setting::set(['x' => 'a=1']);

        $this->assertSame(['a=1'], setting('x', null, ':'));
        $this->assertSame(['a' => '1'], setting('x', null, '='));
    }

    /**
     * Saving a setting must invalidate every form of the cached value.
     */
    public function test_saving_clears_both_forms()
    {
        Setting::set(['x' => "a:1\nb:2"]);
        setting('x');
        setting_array('x');

        Setting::set(['x' => 'c:3']);

        $this->assertSame(['c' => '3'], setting_array('x'));
        $this->assertStringContainsString('c:3', setting('x'));
    }

    /**
     * A falsy value is a real value, not a cache miss.
     */
    public function test_falsy_values_are_cached()
    {
        Setting::set(['zero' => '0', 'empty' => '']);

        setting('zero');
        setting('empty');

        DB::enableQueryLog();
        $this->assertSame('0', setting('zero'));
        $this->assertSame('', setting('empty'));
        $this->assertCount(0, DB::getQueryLog());
    }

    /**
     * A missing setting is cached too, so a default doesn't cost a query on
     * every request.
     */
    public function test_missing_setting_is_cached()
    {
        $this->assertSame('fallback', setting('nope', 'fallback'));

        DB::enableQueryLog();
        $this->assertSame('fallback', setting('nope', 'fallback'));
        $this->assertCount(0, DB::getQueryLog());
    }

    /**
     * The default of one caller must not leak into the next one.
     */
    public function test_default_is_not_cached()
    {
        $this->assertSame('one', setting('nope', 'one'));
        $this->assertSame('two', setting('nope', 'two'));
        $this->assertNull(setting('nope'));
    }

    /**
     * Setting::cache() with a null value has always meant "invalidate", so it
     * must keep meaning that.
     */
    public function test_caching_null_invalidates()
    {
        Setting::set(['x' => 'one']);
        setting('x');

        DB::table('settings')->where('key', 'x')->update(['value' => 'two']);
        Setting::cache('x', null);

        $this->assertSame('two', setting('x'));
    }

    /**
     * Splitting a missing setting must not pass null to trim(), which is
     * deprecated on PHP 8.5.
     */
    public function test_array_form_of_a_missing_setting()
    {
        $this->assertSame([''], setting_array('nope'));
    }

    /**
     * Code that lists the settings as rows, an admin panel's index for one, calls
     * get() with a list of columns on an instance. The static get($key) took that
     * list for a key and failed with "Array to string conversion".
     */
    public function test_get_with_a_list_of_columns_returns_the_rows()
    {
        Setting::set(['a' => 'one', 'b' => 'two']);

        $rows = (new Setting)->get(['key', 'value']);

        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Collection::class, $rows);
        $this->assertSame(['a' => 'one', 'b' => 'two'], $rows->pluck('value', 'key')->all());
        $this->assertSame('one', Setting::get('a'));
    }

    /**
     * A cold cache must cost one query for all settings, not one per key: a page
     * reads several settings and they expire together.
     */
    public function test_cold_cache_loads_all_settings_with_one_query()
    {
        Setting::set(['a' => 'one', 'b' => 'two', 'c' => '0']);
        cache()->flush();

        DB::enableQueryLog();
        $this->assertSame('one', setting('a'));
        $this->assertSame('two', setting('b'));
        $this->assertSame('0', setting('c'));
        $this->assertSame('fallback', setting('nope', 'fallback'));
        $this->assertNull(setting('nope'));
        $this->assertCount(1, DB::getQueryLog(), 'One query for all settings, the missing key included');
    }

    /**
     * Warming the cache must pick up a value that changed in the database
     * behind the back of the cache.
     */
    public function test_cold_cache_reads_current_values()
    {
        Setting::set(['a' => 'one', 'b' => 'two']);
        setting('a');
        setting('b');

        DB::table('settings')->where('key', 'b')->update(['value' => 'three']);
        cache()->flush();
        $this->newRequest();

        $this->assertSame('three', setting('b'));
        $this->assertSame('one', setting('a'));
    }

    /**
     * Warming the cache for one missing key must not overwrite a value that is
     * already cached, such as one stored with Setting::cache().
     */
    public function test_cold_cache_keeps_values_that_are_already_cached()
    {
        Setting::set(['a' => 'one', 'b' => 'two']);
        cache()->flush();
        Setting::cache('a', 'override');

        $this->assertSame('two', setting('b'));
        $this->assertSame('override', setting('a'));
    }

    /**
     * A warm cache must cost one cache lookup per request, however many settings a
     * page reads. With the database cache driver every lookup is a query, and a
     * layout reading a dozen settings ran a dozen of them.
     */
    public function test_warm_cache_costs_one_lookup_per_request()
    {
        config(['cache.default' => 'database']);
        Schema::create('cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });
        Setting::set(['a' => 'one', 'b' => "x:1\ny:2", 'c' => '0']);
        setting('a');
        $this->newRequest();

        DB::enableQueryLog();
        $this->assertSame('one', setting('a'));
        $this->assertSame(['x' => '1', 'y' => '2'], setting_array('b'));
        $this->assertSame('0', setting('c'));
        $this->assertSame('fallback', setting('nope', 'fallback'));
        $this->assertSame('one', setting('a'));

        $queries = array_column(DB::getQueryLog(), 'query');
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('cache', $queries[0]);
    }

    /**
     * Saving a setting must show in a read later in the same request, also when
     * the entry was already read in that request.
     */
    public function test_saved_setting_is_read_back_in_the_same_request()
    {
        Setting::set(['a' => 'one', 'b' => 'two']);
        $this->assertSame('one', setting('a'));

        Setting::set(['a' => 'three']);
        $this->assertSame('three', setting('a'));
        $this->assertSame('two', setting('b'));

        Setting::where('key', 'b')->first()->delete();
        $this->assertNull(setting('b'));
    }

    /**
     * MySQL compares the key without looking at case, so setting('contact') has always
     * found a setting stored as "Contact" there. Reading from the cached array must too.
     */
    public function test_key_in_another_case_finds_the_setting()
    {
        Setting::set(['Contact' => "a:1\nb:2", 'CAFÉ' => 'open']);

        $this->assertSame("a:1\nb:2", setting('contact'));
        $this->assertSame(['a' => '1', 'b' => '2'], setting_array('CONTACT'));
        $this->assertSame('open', setting('café', 'fallback'));
    }

    /**
     * A database that does look at case can hold both, and then each is its own setting.
     */
    public function test_exact_key_wins_over_a_key_in_another_case()
    {
        Setting::set(['Contact' => 'upper', 'contact' => 'lower']);

        $this->assertSame('upper', setting('Contact'));
        $this->assertSame('lower', setting('contact'));
    }

    /**
     * An exact key without a value falls back to the default, not to a key in another case.
     */
    public function test_exact_key_without_a_value_uses_the_default()
    {
        DB::table('settings')->insert([
            ['key' => 'Contact', 'value' => 'upper'],
            ['key' => 'contact', 'value' => null],
        ]);

        $this->assertSame('fallback', setting('contact', 'fallback'));
    }

    /**
     * Start what Laravel sees as a new request: the memoized cache is emptied, the
     * cache store itself is kept.
     */
    private function newRequest()
    {
        $this->app->forgetScopedInstances();
    }
}
