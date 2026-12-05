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
 * Strings for cachestore_memcachedshared.
 *
 * @package    cachestore_memcachedshared
 * @copyright  2026 DevLMS
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['compression'] = 'Compress large values';
$string['compression_help'] = 'Memcached compresses values over 2 KB before sending them. This saves memory and network time for large caches such as course module information, at a small CPU cost.';
$string['locktimeout'] = 'Lock timeout';
$string['locktimeout_help'] = 'Seconds after which a lock that was never released expires, for example when a process was killed while holding it.';
$string['lockwait'] = 'Lock wait';
$string['lockwait_help'] = 'Seconds to wait for a lock that another process holds before giving up. Moodle locks some caches, such as course module information, so that only one process rebuilds them at a time.';
$string['noextension'] = 'The PHP memcached extension is not installed on this web server.';
$string['noserveranswered'] = 'None of these servers answered. Check the host names and ports, and that Memcached accepts connections from this web server.';
$string['pluginname'] = 'Memcached (shared)';
$string['prefix'] = 'Key prefix';
$string['prefix_help'] = 'Added to the start of every key. Use a different prefix for each Moodle site that uses the same Memcached servers. Letters, digits, hyphens and underscores only.';
$string['prefixinvalid'] = 'Use letters, digits, hyphens and underscores only.';
$string['privacy:metadata:memcached'] = 'Cached data is a copy of data Moodle already holds, sent to the Memcached servers configured for this store.';
$string['privacy:metadata:memcached:data'] = 'The cached data, which can include data about users.';
$string['serverinvalid'] = 'This line is not a server: {$a}. Use host, host:port or host:port:weight.';
$string['servers'] = 'Servers';
$string['servers_help'] = 'One server per line, as host, host:port or host:port:weight, for example cache1.example.edu:11211. Every web server must list the same servers in the same order. Keys are spread across them by consistent hashing.';
