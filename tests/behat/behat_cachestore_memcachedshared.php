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
 * Steps for the shared Memcached cache store.
 *
 * @package    cachestore_memcachedshared
 * @category   test
 * @copyright  2026 DevLMS
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// NOTE: no MOODLE_INTERNAL test here, this file may be required by behat before including /config.php.

require_once(__DIR__ . '/../../../../../lib/behat/behat_base.php');

/**
 * Steps for the shared Memcached cache store.
 */
class behat_cachestore_memcachedshared extends behat_base {
    /**
     * Skip the scenario when no Memcached test servers are configured, so a missing server never looks like a pass.
     *
     * @Given /^Memcached test servers are available$/
     */
    public function memcached_test_servers_are_available(): void {
        require_once(__DIR__ . '/../../lib.php');
        if (
            !defined('TEST_CACHESTORE_MEMCACHEDSHARED_TESTSERVERS')
                || !cachestore_memcachedshared::are_requirements_met()
        ) {
            if (defined('TEST_CACHESTORE_MEMCACHEDSHARED_REQUIRED') && TEST_CACHESTORE_MEMCACHEDSHARED_REQUIRED) {
                throw new \Behat\Mink\Exception\ExpectationException('Memcached test servers are required', $this->getSession());
            }
            throw new \Moodle\BehatExtension\Exception\SkippedException('No Memcached test servers');
        }
    }

    /**
     * Type the configured test servers into a field.
     *
     * @When /^I set the field "(?P<field_string>[^"]*)" to the Memcached test servers$/
     * @param string $field
     */
    public function i_set_the_field_to_the_memcached_test_servers(string $field): void {
        $this->execute('behat_forms::i_set_the_field_to', [$field, TEST_CACHESTORE_MEMCACHEDSHARED_TESTSERVERS]);
    }

    /**
     * Add a store on the test servers and keep a cache definition in it.
     *
     * @Given /^the "(?P<definition_string>[^"]*)" cache is kept in a Memcached \(shared\) store$/
     * @param string $definition Such as core/coursemodinfo.
     */
    public function the_cache_is_kept_in_a_memcached_store(string $definition): void {
        require_once(__DIR__ . '/../../lib.php');
        $writer = \core_cache\config_writer::instance();
        $writer->add_store_instance('Behat shared', 'memcachedshared', [
            'servers' => TEST_CACHESTORE_MEMCACHEDSHARED_TESTSERVERS,
            'prefix' => 'behat_' . substr(md5($GLOBALS['CFG']->wwwroot), 0, 6),
        ]);
        $writer->set_definition_mappings($definition, ['Behat shared']);
        \core_cache\helper::purge_by_definition('core', explode('/', $definition)[1]);
    }
}
