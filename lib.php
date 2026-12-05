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

/**
 * The shared Memcached cache store.
 *
 * @package    cachestore_memcachedshared
 * @copyright  2026 DevLMS
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use core_cache\configurable_cache_interface;
use core_cache\definition;
use core_cache\key_aware_cache_interface;
use core_cache\lockable_cache_interface;
use core_cache\store;

/**
 * Application caches in Memcached, with locking, and purges that never empty the server.
 *
 * Purging cannot delete keys (Memcached cannot list them), so every value is stamped with two version numbers,
 * one for the store instance and one for the cache definition, kept in Memcached itself. A purge raises the
 * version; values with an older stamp are misses from then on and age out on their own. Other programs'
 * data on the same servers is never touched.
 *
 * @package    cachestore_memcachedshared
 * @copyright  2026 DevLMS
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cachestore_memcachedshared extends store implements
    configurable_cache_interface,
    key_aware_cache_interface,
    lockable_cache_interface
{
    /** @var int Memcached reads expiry values above this many seconds as a Unix time. */
    public const MAX_RELATIVE_EXPIRY = 2592000;

    /** @var int Milliseconds to wait for a connection before a server counts as down. */
    public const CONNECT_TIMEOUT_MS = 500;

    /** @var int Microseconds to wait for a reply on an open connection. */
    public const IO_TIMEOUT_US = 1000000;

    /** @var string The store instance name. */
    protected $name;

    /** @var string Key prefix set by the admin. */
    protected string $prefix = '';

    /** @var string Raw server list from the configuration. */
    protected string $servers = '';

    /** @var bool Whether Memcached compresses large values. */
    protected bool $compression = true;

    /** @var int Seconds to wait for a lock held by someone else. */
    protected int $lockwait = 60;

    /** @var int Seconds after which a lock that was never released expires. */
    protected int $locktimeout = 600;

    /** @var Memcached|null The client, null when the extension is missing or there are no servers. */
    protected ?Memcached $client = null;

    /** @var definition|null The cache definition. */
    protected ?definition $definition = null;

    /** @var string Start of every key for this store instance. */
    protected string $base = '';

    /** @var string Start of every key for this definition. */
    protected string $defbase = '';

    /** @var array|null Store and definition versions last read, [store, definition]. */
    protected ?array $versions = null;

    /** @var bool|null Whether a server answered, once checked. */
    protected ?bool $ready = null;

    /** @var array|null Locks held by this process, key => owner; null until the first one. */
    protected ?array $locks = null;

    /**
     * Set up the store from its configuration.
     *
     * @param string $name Instance name.
     * @param array $configuration
     */
    public function __construct($name, array $configuration = []) {
        $this->name = $name;
        $this->servers = (string) ($configuration['servers'] ?? '');
        $this->prefix = (string) ($configuration['prefix'] ?? '');
        $this->compression = !empty($configuration['compression']) || !array_key_exists('compression', $configuration);
        if (isset($configuration['lockwait'])) {
            $this->lockwait = max(0, (int) $configuration['lockwait']);
        }
        if (isset($configuration['locktimeout'])) {
            $this->locktimeout = max(1, (int) $configuration['locktimeout']);
        }
        $this->base = $this->prefix . 'mcs:' . substr(md5($name), 0, 8) . ':';
        $servers = self::parse_servers($this->servers);
        if (!self::are_requirements_met() || !$servers) {
            return;
        }
        $client = new Memcached();
        $client->setOptions([
            // Consistent hashing: adding a server moves only a share of the keys.
            Memcached::OPT_DISTRIBUTION => Memcached::DISTRIBUTION_CONSISTENT,
            Memcached::OPT_LIBKETAMA_COMPATIBLE => true,
            Memcached::OPT_CONNECT_TIMEOUT => self::CONNECT_TIMEOUT_MS,
            Memcached::OPT_POLL_TIMEOUT => self::CONNECT_TIMEOUT_MS,
            Memcached::OPT_SEND_TIMEOUT => self::IO_TIMEOUT_US,
            Memcached::OPT_RECV_TIMEOUT => self::IO_TIMEOUT_US,
            // Never drop a failing server from the pool: when it comes back its keys move back too,
            // and the version keys it still holds would make old values visible again.
            Memcached::OPT_REMOVE_FAILED_SERVERS => false,
            Memcached::OPT_COMPRESSION => $this->compression,
        ]);
        $client->addServers($servers);
        $this->client = $client;
    }

    /**
     * Whether the PHP memcached extension is there.
     *
     * @return bool
     */
    public static function are_requirements_met() {
        return extension_loaded('memcached');
    }

    /**
     * Only application caches: session caches need to list keys, which Memcached cannot do.
     *
     * @param int $mode
     * @return bool
     */
    public static function is_supported_mode($mode) {
        return $mode === self::MODE_APPLICATION;
    }

    /**
     * Native expiry, and values come back as copies. Not searchable, and no guarantee: Memcached evicts.
     *
     * @param array $configuration
     * @return int
     */
    public static function get_supported_features(array $configuration = []) {
        return self::SUPPORTS_NATIVE_TTL + self::DEREFERENCES_OBJECTS;
    }

    /**
     * Application caches only.
     *
     * @param array $configuration
     * @return int
     */
    public static function get_supported_modes(array $configuration = []) {
        return self::MODE_APPLICATION;
    }

    /**
     * Server lines as [host, port, weight]: "host", "host:port" or "host:port:weight".
     *
     * @param string $text
     * @return array[]
     */
    public static function parse_servers(string $text): array {
        $servers = [];
        foreach (preg_split('/\R/', $text) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = explode(':', $line);
            $servers[] = [$parts[0], isset($parts[1]) && $parts[1] !== '' ? (int) $parts[1] : 11211,
                isset($parts[2]) ? (int) $parts[2] : 0];
        }
        return $servers;
    }

    /**
     * The expiry value Memcached expects for a time to live in seconds.
     *
     * @param int $ttl
     * @return int
     */
    public static function expiry(int $ttl): int {
        if ($ttl <= 0) {
            return 0;
        }
        return $ttl > self::MAX_RELATIVE_EXPIRY ? time() + $ttl : $ttl;
    }

    /**
     * The instance name.
     *
     * @return string
     */
    public function my_name() {
        return $this->name;
    }

    /**
     * Prepare for one cache definition.
     *
     * @param definition $definition
     * @return bool
     */
    public function initialise(definition $definition) {
        $this->definition = $definition;
        $this->defbase = $this->base . substr(md5($definition->generate_definition_hash()), 0, 12) . ':';
        $this->versions = null;
        return true;
    }

    /**
     * Whether initialise() was called.
     *
     * @return bool
     */
    public function is_initialised() {
        return $this->definition !== null;
    }

    /**
     * Whether at least one server answers.
     *
     * @return bool
     */
    public function is_ready() {
        if ($this->ready === null) {
            $this->ready = false;
            if ($this->client) {
                foreach ((array) $this->client->getVersion() as $version) {
                    if ($version && $version !== '255.255.255') {
                        $this->ready = true;
                        break;
                    }
                }
            }
        }
        return $this->ready;
    }

    /**
     * The key holding this definition's version.
     *
     * @return string
     */
    public function version_key(): string {
        return $this->defbase . 'v';
    }

    /**
     * The key holding this store instance's version.
     *
     * @return string
     */
    protected function store_version_key(): string {
        return $this->base . 'v';
    }

    /**
     * The Memcached key for a cache key. Plain keys are used when they fit; anything long or with spaces or
     * control characters is hashed. The k/h marker keeps a plain key from ever equalling a hashed one.
     *
     * @param string|int $key
     * @return string
     */
    protected function data_key($key): string {
        $key = (string) $key;
        $plain = $this->defbase . 'k' . $key;
        if (strlen($plain) <= 250 && preg_match('/^[\x21-\x7e]+$/', $plain)) {
            return $plain;
        }
        return $this->defbase . 'h' . sha1($key);
    }

    /**
     * The key for a lock. Locks are not versioned: a purge must not release them.
     *
     * @param string|int $key
     * @return string
     */
    protected function lock_key($key): string {
        return $this->defbase . 'l' . sha1((string) $key);
    }

    /**
     * The version stamp from a multi-get result, or null if either version is missing.
     *
     * @param array $found
     * @return string|null
     */
    protected function stamp_from(array $found): ?string {
        $store = $found[$this->store_version_key()] ?? null;
        $def = $found[$this->version_key()] ?? null;
        if ($store === null || $def === null) {
            return null;
        }
        $this->versions = [$store, $def];
        return $store . '/' . $def;
    }

    /**
     * Read values for keys together with the versions, in one round trip.
     *
     * @param array $keys Cache keys.
     * @return array|null Cache key => value for the keys found with the current stamp; null on server error.
     */
    protected function read(array $keys): ?array {
        if (!$this->client) {
            return null;
        }
        $map = [];
        foreach ($keys as $key) {
            $map[$this->data_key($key)] = $key;
        }
        $found = $this->client->getMulti(array_merge([$this->store_version_key(), $this->version_key()], array_keys($map)));
        if ($found === false) {
            return null;
        }
        $stamp = $this->stamp_from($found);
        $values = [];
        if ($stamp === null) {
            return $values;
        }
        foreach ($map as $memkey => $key) {
            $item = $found[$memkey] ?? null;
            if (is_array($item) && ($item[0] ?? null) === $stamp && array_key_exists(1, $item)) {
                $values[$key] = $item[1];
            }
        }
        return $values;
    }

    /**
     * The current stamp for writing, making the version keys if they are missing.
     *
     * @return string|null Null if the servers cannot be reached.
     */
    protected function write_stamp(): ?string {
        if (!$this->client) {
            return null;
        }
        if ($this->versions === null) {
            $found = $this->client->getMulti([$this->store_version_key(), $this->version_key()]);
            if ($found === false) {
                return null;
            }
            foreach ([$this->store_version_key(), $this->version_key()] as $key) {
                if (!isset($found[$key])) {
                    $found[$key] = $this->new_version($key);
                    if ($found[$key] === null) {
                        return null;
                    }
                }
            }
            $this->stamp_from($found);
        }
        return $this->versions[0] . '/' . $this->versions[1];
    }

    /**
     * Create a version key with a random start, or read the one another process created first.
     * A random start means a version key that was lost and made again never matches old values.
     *
     * @param string $key
     * @return int|null
     */
    protected function new_version(string $key): ?int {
        $version = random_int(1, PHP_INT_MAX >> 1);
        if ($this->client->add($key, $version)) {
            return $version;
        }
        if ($this->client->getResultCode() !== Memcached::RES_NOTSTORED) {
            return null;
        }
        $existing = $this->client->get($key);
        return $existing === false ? null : (int) $existing;
    }

    /**
     * Get one value.
     *
     * @param string|int $key
     * @return mixed The value, or false if not found.
     */
    public function get($key) {
        $values = $this->read([$key]);
        return $values && array_key_exists($key, $values) ? $values[$key] : false;
    }

    /**
     * Get several values.
     *
     * @param array $keys
     * @return array Key => value, false for those not found.
     */
    public function get_many($keys) {
        $values = $this->read($keys) ?? [];
        $result = [];
        foreach ($keys as $key) {
            $result[$key] = array_key_exists($key, $values) ? $values[$key] : false;
        }
        return $result;
    }

    /**
     * Store one value.
     *
     * @param string|int $key
     * @param mixed $data
     * @return bool
     */
    public function set($key, $data) {
        $stamp = $this->write_stamp();
        if ($stamp === null) {
            return false;
        }
        return $this->client->set($this->data_key($key), [$stamp, $data], self::expiry($this->ttl()));
    }

    /**
     * Store several values.
     *
     * @param array $keyvaluearray Items with 'key' and 'value'.
     * @return int How many were stored.
     */
    public function set_many(array $keyvaluearray) {
        $stamp = $this->write_stamp();
        if ($stamp === null) {
            return 0;
        }
        $items = [];
        foreach ($keyvaluearray as $pair) {
            $items[$this->data_key($pair['key'])] = [$stamp, $pair['value']];
        }
        // One set per item: setMulti() reports success for items Memcached refused (too large), and the
        // extension sends them one by one anyway, so this costs no extra round trips.
        $expiry = self::expiry($this->ttl());
        $count = 0;
        foreach ($items as $memkey => $item) {
            $count += $this->client->set($memkey, $item, $expiry) ? 1 : 0;
        }
        return $count;
    }

    /**
     * Delete one value.
     *
     * @param string|int $key
     * @return bool Whether it was there.
     */
    public function delete($key) {
        return $this->client ? $this->client->delete($this->data_key($key)) : false;
    }

    /**
     * Delete several values.
     *
     * @param array $keys
     * @return int How many were there.
     */
    public function delete_many(array $keys) {
        if (!$this->client || !$keys) {
            return 0;
        }
        $results = $this->client->deleteMulti(array_map([$this, 'data_key'], $keys));
        return count(array_filter((array) $results, fn($r) => $r === true));
    }

    /**
     * Empty this cache: raise its version. Other caches and other programs' keys are untouched.
     *
     * @return bool
     */
    public function purge() {
        return $this->bump($this->version_key());
    }

    /**
     * The instance is being deleted: raise the store version, which empties every cache it held.
     */
    public function instance_deleted() {
        $this->bump($this->store_version_key());
    }

    /**
     * Raise a version key, or start it again at random if it is missing.
     *
     * @param string $key
     * @return bool
     */
    protected function bump(string $key): bool {
        $this->versions = null;
        if (!$this->client) {
            return false;
        }
        if ($this->client->increment($key) !== false) {
            return true;
        }
        if ($this->client->getResultCode() === Memcached::RES_NOTFOUND) {
            return $this->new_version($key) !== null;
        }
        return false;
    }

    /**
     * Whether a key has a current value.
     *
     * @param string|int $key
     * @return bool
     */
    public function has($key) {
        $values = $this->read([$key]);
        return $values !== null && array_key_exists($key, $values);
    }

    /**
     * Whether any of the keys has a current value.
     *
     * @param array $keys
     * @return bool
     */
    public function has_any(array $keys) {
        return (bool) $this->read($keys);
    }

    /**
     * Whether all keys have current values.
     *
     * @param array $keys
     * @return bool
     */
    public function has_all(array $keys) {
        $values = $this->read($keys);
        return $values !== null && count($values) === count(array_unique($keys));
    }

    /**
     * Take a lock, waiting up to the lock wait for its owner to release it.
     *
     * @param string $key
     * @param string $ownerid
     * @return bool
     */
    public function acquire_lock($key, $ownerid) {
        if (!$this->client) {
            return false;
        }
        $lockkey = $this->lock_key($key);
        $start = microtime(true);
        $until = $start + $this->lockwait;
        do {
            if ($this->client->add($lockkey, (string) $ownerid, self::expiry($this->locktimeout))) {
                if ($this->locks === null) {
                    \core_shutdown_manager::register_function([$this, 'shutdown_release_locks']);
                    $this->locks = [];
                }
                $this->locks[$key] = $ownerid;
                return true;
            }
            // Poll often at first, then about once a second for long-held locks, staggered.
            $delay = (microtime(true) - $start < 5) ? random_int(100, 110) : random_int(1000, 1100);
            if (microtime(true) + $delay / 1000 > $until) {
                break;
            }
            usleep($delay * 1000);
        } while (true);
        return false;
    }

    /**
     * Who holds a lock.
     *
     * @param string $key
     * @param string $ownerid
     * @return bool|null True if this owner holds it, false if another does, null if nobody does.
     */
    public function check_lock_state($key, $ownerid) {
        if (!$this->client) {
            return null;
        }
        $owner = $this->client->get($this->lock_key($key));
        if ($owner === false) {
            return null;
        }
        return $owner === (string) $ownerid;
    }

    /**
     * Release a lock this owner holds.
     *
     * @param string $key
     * @param string $ownerid
     * @return bool
     */
    public function release_lock($key, $ownerid) {
        if ($this->check_lock_state($key, $ownerid) !== true) {
            return false;
        }
        unset($this->locks[$key]);
        return $this->client->delete($this->lock_key($key));
    }

    /**
     * Release locks left held at the end of the request, as the Redis store does.
     */
    public function shutdown_release_locks() {
        foreach ((array) $this->locks as $key => $ownerid) {
            debugging('Automatically releasing Memcached cache lock: ' . $key . ' (' . $ownerid .
                ') - did somebody forget to call release_lock()?', DEBUG_DEVELOPER);
            $this->release_lock($key, $ownerid);
        }
    }

    /**
     * The definition's time to live in seconds.
     *
     * @return int
     */
    protected function ttl(): int {
        return $this->definition ? (int) $this->definition->get_ttl() : 0;
    }

    /**
     * Configuration from the add-instance form.
     *
     * @param stdClass $data
     * @return array
     */
    public static function config_get_configuration_array($data) {
        return [
            'servers' => trim((string) $data->servers),
            'prefix' => (string) ($data->prefix ?? ''),
            'compression' => !empty($data->compression),
            'lockwait' => (int) ($data->lockwait ?? 60),
            'locktimeout' => (int) ($data->locktimeout ?? 600),
        ];
    }

    /**
     * Fill the edit form from a configuration.
     *
     * @param moodleform $editform
     * @param array $config
     */
    public static function config_set_edit_form_data(moodleform $editform, array $config) {
        $editform->set_data([
            'servers' => $config['servers'] ?? '',
            'prefix' => $config['prefix'] ?? '',
            'compression' => !empty($config['compression']),
            'lockwait' => $config['lockwait'] ?? 60,
            'locktimeout' => $config['locktimeout'] ?? 600,
        ]);
    }

    /**
     * An instance for core's own cache tests, when test servers are configured.
     *
     * @param definition $definition
     * @return self|false
     */
    public static function initialise_test_instance(definition $definition) {
        if (!self::are_requirements_met() || !defined('TEST_CACHESTORE_MEMCACHEDSHARED_TESTSERVERS')) {
            return false;
        }
        $store = new self('Memcached (shared) test', self::unit_test_configuration());
        $store->initialise($definition);
        return $store;
    }

    /**
     * Configuration for unit tests.
     *
     * @return array
     */
    public static function unit_test_configuration() {
        if (!defined('TEST_CACHESTORE_MEMCACHEDSHARED_TESTSERVERS')) {
            return [];
        }
        return ['servers' => TEST_CACHESTORE_MEMCACHEDSHARED_TESTSERVERS, 'prefix' => 'phpunit_'];
    }

    /**
     * Whether test servers are configured.
     *
     * @return bool
     */
    public static function ready_to_be_used_for_testing() {
        return defined('TEST_CACHESTORE_MEMCACHEDSHARED_TESTSERVERS');
    }
}
