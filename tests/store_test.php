<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace cachestore_memcachedshared;

use core_cache\definition;
use core_cache\store;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/cache/stores/memcachedshared/lib.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\cachestore_memcachedshared::class)]
/**
 * Tests for the shared Memcached cache store, against real Memcached servers.
 *
 * @package    cachestore_memcachedshared
 * @category   test
 * @copyright  2026 DevLMS
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \cachestore_memcachedshared
 */
final class store_test extends \advanced_testcase {
    /** @var \cachestore_memcachedshared[] Stores made by a test, purged afterwards. */
    private array $stores = [];

    /** @var string Key prefix for this test only. */
    private string $prefix = '';

    /**
     * Skip unless the servers are configured, but fail if CI said they must be there.
     */
    protected function setUp(): void {
        $this->prefix = 'phpunit_' . random_string(6) . '_';
        parent::setUp();
        if (
            !\cachestore_memcachedshared::are_requirements_met()
                || !defined('TEST_CACHESTORE_MEMCACHEDSHARED_TESTSERVERS')
        ) {
            if (defined('TEST_CACHESTORE_MEMCACHEDSHARED_REQUIRED') && TEST_CACHESTORE_MEMCACHEDSHARED_REQUIRED) {
                $this->fail('Memcached test servers are required here but the extension or the define is missing');
            }
            $this->markTestSkipped('No Memcached test servers');
        }
    }

    /**
     * Purge what the test wrote.
     */
    protected function tearDown(): void {
        foreach ($this->stores as $store) {
            $store->purge();
        }
        $this->stores = [];
        parent::tearDown();
    }

    /**
     * A store for an application cache definition, ready to use.
     *
     * @param string $area Definition area, so tests can use two definitions.
     * @param array $config Extra configuration.
     * @param int $ttl Definition time to live, 0 for none.
     * @return \cachestore_memcachedshared
     */
    private function store(string $area = 'a', array $config = [], int $ttl = 0): \cachestore_memcachedshared {
        // Not load_adhoc(): it ignores the ttl option.
        $definition = definition::load('cachestore_memcachedshared/' . $area, [
            'mode' => store::MODE_APPLICATION,
            'component' => 'cachestore_memcachedshared',
            'area' => $area,
            'ttl' => $ttl,
        ]);
        // A fresh prefix per test: a lock left by an earlier, crashed run must not fail this one.
        $config += ['prefix' => $this->prefix] + \cachestore_memcachedshared::unit_test_configuration();
        $store = new \cachestore_memcachedshared('test', $config);
        $store->initialise($definition);
        $this->stores[] = $store;
        return $store;
    }

    /**
     * A raw client on the same servers, to look behind the store's back.
     *
     * @return \Memcached
     */
    private function raw(): \Memcached {
        $client = new \Memcached();
        // Same hashing as the store, or keys are looked for on the wrong server.
        $client->setOption(\Memcached::OPT_DISTRIBUTION, \Memcached::DISTRIBUTION_CONSISTENT);
        $client->setOption(\Memcached::OPT_LIBKETAMA_COMPATIBLE, true);
        foreach (\cachestore_memcachedshared::parse_servers(TEST_CACHESTORE_MEMCACHEDSHARED_TESTSERVERS) as $server) {
            $client->addServer($server[0], $server[1], $server[2]);
        }
        return $client;
    }

    /**
     * When CI says the servers are there, the store must be usable: the core conformance test skips itself otherwise.
     */
    public function test_servers_are_usable(): void {
        $this->assertTrue(\cachestore_memcachedshared::are_requirements_met());
        $this->assertTrue($this->store()->is_ready());
    }

    /**
     * Values of every type come back as they went in; many at once too.
     */
    public function test_set_get_many_delete(): void {
        $store = $this->store();
        $object = (object) ['course' => 42, 'name' => 'Network Defence'];

        $this->assertTrue($store->set('s', 'text'));
        $this->assertTrue($store->set('i', 7));
        $this->assertTrue($store->set('o', $object));
        $this->assertSame(3, $store->set_many([
            ['key' => 'm1', 'value' => [1, 2]],
            ['key' => 'm2', 'value' => false],
            ['key' => 'm3', 'value' => '0'],
        ]));

        $this->assertSame('text', $store->get('s'));
        $this->assertSame(7, $store->get('i'));
        $this->assertEquals($object, $store->get('o'));
        $this->assertSame(['m1' => [1, 2], 'm3' => '0', 'nope' => false], $store->get_many(['m1', 'm3', 'nope']));
        $this->assertTrue($store->has('m2'), 'A stored false is still stored');
        $this->assertFalse($store->has('nope'));
        $this->assertTrue($store->has_any(['nope', 's']));
        $this->assertFalse($store->has_all(['nope', 's']));

        $this->assertTrue($store->delete('s'));
        $this->assertFalse($store->get('s'));
        $this->assertSame(2, $store->delete_many(['i', 'o']));
        $this->assertFalse($store->get('i'));
    }

    /**
     * A purge by one web server is seen at once by another, even one that already read the values.
     */
    public function test_purge_is_seen_by_another_instance(): void {
        $first = $this->store();
        $second = $this->store();
        $first->set('k', 'v1');
        $this->assertSame('v1', $second->get('k'));

        $second->purge();

        $this->assertFalse($first->get('k'));
        $this->assertFalse($first->has('k'));
        $first->set('k', 'v2');
        $this->assertSame('v2', $second->get('k'), 'Values written after the purge are visible');
    }

    /**
     * Purging one cache leaves other caches, and other programs' data on the same server, alone.
     */
    public function test_purge_is_scoped(): void {
        $a = $this->store('a');
        $b = $this->store('b');
        $raw = $this->raw();
        $raw->set('another-app:session', 'keep me');
        $a->set('k', 'a');
        $b->set('k', 'b');

        $a->purge();

        $this->assertFalse($a->get('k'));
        $this->assertSame('b', $b->get('k'));
        $this->assertSame('keep me', $raw->get('another-app:session'));
        $raw->delete('another-app:session');
    }

    /**
     * Deleting the store instance hides every cache it held.
     */
    public function test_instance_deleted_hides_all_caches(): void {
        $a = $this->store('a');
        $b = $this->store('b');
        $a->set('k', 'a');
        $b->set('k', 'b');

        $a->instance_deleted();

        $this->assertFalse($this->store('a')->get('k'));
        $this->assertFalse($this->store('b')->get('k'));
    }

    /**
     * If Memcached drops the version key (eviction, restart of one server), old values must not come back.
     */
    public function test_lost_version_key_hides_old_values(): void {
        $store = $this->store();
        $store->set('k', 'old');
        $this->raw()->delete($store->version_key());

        $this->assertFalse($store->get('k'));
        $this->assertFalse($this->store()->get('k'));
    }

    /**
     * Keys longer than Memcached's 250 bytes, or with spaces and control characters, still work and stay distinct.
     */
    public function test_long_and_odd_keys(): void {
        $store = $this->store();
        $long = str_repeat('section ', 60);
        $this->assertTrue($store->set($long . 'a', 1));
        $this->assertTrue($store->set($long . 'b', 2));
        $this->assertTrue($store->set("tab\tnew\nline", 3));

        $this->assertSame(1, $store->get($long . 'a'));
        $this->assertSame(2, $store->get($long . 'b'));
        $this->assertSame(3, $store->get("tab\tnew\nline"));
    }

    /**
     * A value larger than Memcached's item limit is refused, not thrown.
     */
    public function test_oversized_value_is_refused(): void {
        $store = $this->store();
        $big = random_bytes(3 * 1024 * 1024);

        $this->assertFalse($store->set('big', $big));
        $this->assertFalse($store->get('big'));
        $this->assertSame(1, $store->set_many([['key' => 'big', 'value' => $big], ['key' => 'small', 'value' => 'ok']]));
        $this->assertSame('ok', $store->get('small'));
    }

    /**
     * Memcached reads expiry times over 30 days as a Unix time, so long time-to-live values are converted.
     */
    public function test_expiry_for_ttl(): void {
        $this->assertSame(0, \cachestore_memcachedshared::expiry(0));
        $this->assertSame(600, \cachestore_memcachedshared::expiry(600));
        $this->assertSame(30 * DAYSECS, \cachestore_memcachedshared::expiry(30 * DAYSECS));
        $now = time();
        $expiry = \cachestore_memcachedshared::expiry(60 * DAYSECS);
        $this->assertGreaterThanOrEqual($now + 60 * DAYSECS, $expiry);
        $this->assertLessThanOrEqual(time() + 60 * DAYSECS, $expiry);
    }

    /**
     * A definition with a time to live gets native expiry.
     */
    public function test_ttl_expires(): void {
        $store = $this->store('ttl', [], 1);
        $this->assertTrue($store->set('k', 'v'));
        $this->assertSame('v', $store->get('k'));
        sleep(2);
        $this->assertFalse($store->get('k'));
    }

    /**
     * One owner holds a lock; another waits up to the lock wait, then gives up; only the owner can release it.
     */
    public function test_locks(): void {
        $store = $this->store('a', ['lockwait' => 1]);
        $this->assertTrue($store->acquire_lock('modinfo-12', 'owner1'));
        $this->assertTrue($store->check_lock_state('modinfo-12', 'owner1'));
        $this->assertFalse($store->check_lock_state('modinfo-12', 'owner2'));

        $start = microtime(true);
        $this->assertFalse($store->acquire_lock('modinfo-12', 'owner2'));
        $waited = microtime(true) - $start;
        $this->assertGreaterThan(0.9, $waited, 'The second owner waits for the lock');
        $this->assertLessThan(3, $waited, 'and gives up after the lock wait');

        $this->assertFalse($store->release_lock('modinfo-12', 'owner2'));
        $this->assertTrue($store->release_lock('modinfo-12', 'owner1'));
        $this->assertNull($store->check_lock_state('modinfo-12', 'owner1'));
        $this->assertTrue($store->acquire_lock('modinfo-12', 'owner2'));
        $this->assertTrue($store->release_lock('modinfo-12', 'owner2'));
    }

    /**
     * Locks survive a purge: purging must not let two processes rebuild the same cache at once.
     */
    public function test_locks_survive_purge(): void {
        $store = $this->store('a', ['lockwait' => 0]);
        $this->assertTrue($store->acquire_lock('k', 'owner1'));
        $store->purge();
        $this->assertTrue($store->check_lock_state('k', 'owner1'));
        $this->assertFalse($store->acquire_lock('k', 'owner2'));
        $store->release_lock('k', 'owner1');
    }

    /**
     * A server that is down makes every read a miss within the timeouts; the page does not hang.
     */
    public function test_dead_server_is_a_quick_miss(): void {
        // Port 1 on this host refuses at once; 10.255.255.1 drops packets, so only the connect timeout ends it.
        $store = $this->store('dead', ['servers' => "127.0.0.1:1\n10.255.255.1:11211"]);
        $start = microtime(true);

        $this->assertFalse($store->set('k', 'v'));
        $this->assertFalse($store->get('k'));
        $this->assertSame(['k' => false], $store->get_many(['k']));
        $this->assertFalse($store->is_ready());

        $this->assertLessThan(5, microtime(true) - $start);
    }

    /**
     * What the store says it can do: application caches, native time to live, key checks and locks; no search,
     * no guarantee that data stays (Memcached may evict anything).
     */
    public function test_supported_features(): void {
        $this->assertSame(store::MODE_APPLICATION, \cachestore_memcachedshared::get_supported_modes());
        $features = \cachestore_memcachedshared::get_supported_features();
        $this->assertSame(store::SUPPORTS_NATIVE_TTL, $features & store::SUPPORTS_NATIVE_TTL);
        $this->assertSame(store::IS_SEARCHABLE & 0, $features & store::IS_SEARCHABLE);
        $this->assertSame(0, $features & store::SUPPORTS_DATA_GUARANTEE);
        $store = $this->store();
        $this->assertInstanceOf(\core_cache\key_aware_cache_interface::class, $store);
        $this->assertInstanceOf(\core_cache\lockable_cache_interface::class, $store);
        $this->assertNotInstanceOf(\core_cache\searchable_cache_interface::class, $store);
    }

    /**
     * Server lines: host, host:port, host:port:weight; blank lines and spaces ignored.
     */
    public function test_parse_servers(): void {
        $this->assertSame(
            [['cache1.example.edu', 11211, 0], ['10.0.0.5', 11300, 0], ['cache3', 11211, 2]],
            \cachestore_memcachedshared::parse_servers(" cache1.example.edu\n\n10.0.0.5:11300\r\ncache3:11211:2 \n")
        );
        $this->assertSame([], \cachestore_memcachedshared::parse_servers(''));
    }

    /**
     * The add-instance form's data becomes the configuration.
     */
    public function test_configuration_from_form(): void {
        $data = (object) ['servers' => "cache1:11211\ncache2", 'prefix' => 'mdl_', 'lockwait' => 30, 'locktimeout' => 300,
            'compression' => 1];
        $config = \cachestore_memcachedshared::config_get_configuration_array($data);
        $this->assertSame("cache1:11211\ncache2", $config['servers']);
        $this->assertSame('mdl_', $config['prefix']);
        $this->assertSame(30, $config['lockwait']);
        $this->assertSame(300, $config['locktimeout']);
        $this->assertTrue($config['compression']);
    }
}
