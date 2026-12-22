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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/cache/tests/fixtures/stores.php');
require_once($CFG->dirroot . '/cache/stores/memcachedshared/lib.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\cachestore_memcachedshared::class)]
/**
 * Core's shared cache store tests, run against this store.
 *
 * @package    cachestore_memcachedshared
 * @category   test
 * @copyright  2026 DevLMS
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \cachestore_memcachedshared
 */
final class conformance_test extends \cachestore_tests { // phpcs:ignore moodle.PHPUnit.TestCaseNames.Missing
    /**
     * The store class under test.
     *
     * @return string
     */
    protected function get_class_name() {
        return 'cachestore_memcachedshared';
    }
}
