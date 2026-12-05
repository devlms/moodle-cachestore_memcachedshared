# Memcached (shared) cache store (cachestore_memcachedshared)

A Moodle cache store for Memcached, for sites on Moodle 4.5 LTS to 5.3.

Moodle removed its Memcached store in 4.2 ([MDL-77161](https://moodle.atlassian.net/browse/MDL-77161)). The reasons given were low use, no locking and weak support for several servers. The old store also emptied the whole Memcached server when a cache was purged, unless it was marked as shared, and then it listed every key on the server to delete its own. MoodleHQ's copy of the old store ([moodlehq/moodle-cachestore_memcached](https://github.com/moodlehq/moodle-cachestore_memcached)) is the 4.1 code, unchanged since 2022. Sites that still run Memcached, often next to other apps, had nothing current to use. This store is new code written for those problems.

## What it does differently

- **Purge never empties the server.** Every value is stamped with a version. Purging a cache moves its version on, so old values stop being read and Memcached evicts them in its own time. Other caches, other Moodle sites and other apps on the same servers keep their data.
- **Locking.** Locks use Memcached's `add`, which only one process can win. A waiting process polls for the lock wait you set, then gives up. Locks expire after the lock timeout if a process dies holding one, and a purge does not drop them.
- **Several servers.** Keys are spread with consistent hashing (ketama), so adding or losing a server moves only part of the keys.
- **A dead server is a quick miss.** Short connect and read timeouts. If a server is down, Moodle reads from the database instead of waiting.
- **Long keys work.** Keys over Memcached's 250 byte limit, or with spaces, are hashed.
- **A lost version key cannot bring old values back.** If Memcached drops a version key (restart, eviction), the cache starts empty again rather than serving stale data.

## What it does not do

- **Application caches only.** Session caches need to list keys by prefix, which Memcached cannot do. Use the database or Redis for sessions.
- **No replication.** Each value lives on one server. Losing a server loses those values, and Moodle rebuilds them.
- **Values over 1 MB are refused**, Memcached's default item size. Moodle then rebuilds them each time. Large caches (big course module info) need the server started with a larger item size, for example `memcached -I 4m`.
- **Not shared between different server lists.** Every web server must list the same servers in the same order, or they hash keys differently.
- Memcached can evict any value when it is full. That is normal for a cache: give it enough memory (`-m`).

## Requirements

- Moodle 4.5 to 5.3.
- The PHP `memcached` extension (not `memcache`) on every web server.
- Memcached server (tested with 1.6).

## Set up

1. Install the plugin.
2. Site administration > Plugins > Caching > Configuration: under Installed cache stores, "Memcached (shared)", Add instance.
3. Servers: one per line, `host:port`, or `host:port:weight`. The page checks that at least one answers before saving.
4. Prefix: give each Moodle site on the same servers its own prefix, for example `campus_`.
5. Map the caches you want (Edit mappings) to the new instance.

## Tests

PHPUnit (17 tests, including Moodle's own store conformance test) and Behat, on Moodle 4.5 and 5.3, against a pool of two real Memcached servers in CI. The tests cover purges that keep other caches' keys, locks with two owners, a lock surviving a purge, a lost version key, oversized values, expiry, and a server that does not answer. The Behat tests add an instance through the admin pages, check the error messages, and open a course whose module info is cached in the store.

To run them locally, define the servers in config.php:

```php
define('TEST_CACHESTORE_MEMCACHEDSHARED_TESTSERVERS', "127.0.0.1:11211\n127.0.0.1:11212");
```

## Licence

GPL v3 or later. Made by [DevLMS](https://devlms.com).
