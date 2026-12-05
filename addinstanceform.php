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
 * The form for adding or editing a shared Memcached store.
 *
 * @package    cachestore_memcachedshared
 * @copyright  2026 DevLMS
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * The form for adding or editing a shared Memcached store.
 */
class cachestore_memcachedshared_addinstance_form extends \core_cache\form\cachestore_addinstance_form {
    /**
     * The store's own fields.
     */
    protected function configuration_definition() {
        $form = $this->_form;

        $form->addElement('textarea', 'servers', get_string('servers', 'cachestore_memcachedshared'), ['cols' => 40, 'rows' => 4]);
        $form->setType('servers', PARAM_RAW_TRIMMED);
        $form->addHelpButton('servers', 'servers', 'cachestore_memcachedshared');
        $form->addRule('servers', get_string('required'), 'required');

        $form->addElement('text', 'prefix', get_string('prefix', 'cachestore_memcachedshared'), ['size' => 16]);
        $form->setType('prefix', PARAM_TEXT);
        $form->addHelpButton('prefix', 'prefix', 'cachestore_memcachedshared');
        $form->addRule('prefix', get_string('prefixinvalid', 'cachestore_memcachedshared'), 'regex', '#^[a-zA-Z0-9_\-]*$#');

        $form->addElement('advcheckbox', 'compression', get_string('compression', 'cachestore_memcachedshared'));
        $form->addHelpButton('compression', 'compression', 'cachestore_memcachedshared');
        $form->setDefault('compression', 1);
        $form->setType('compression', PARAM_BOOL);

        $form->addElement('text', 'lockwait', get_string('lockwait', 'cachestore_memcachedshared'), ['size' => 5]);
        $form->setType('lockwait', PARAM_INT);
        $form->setDefault('lockwait', 60);
        $form->addHelpButton('lockwait', 'lockwait', 'cachestore_memcachedshared');

        $form->addElement('text', 'locktimeout', get_string('locktimeout', 'cachestore_memcachedshared'), ['size' => 5]);
        $form->setType('locktimeout', PARAM_INT);
        $form->setDefault('locktimeout', 600);
        $form->addHelpButton('locktimeout', 'locktimeout', 'cachestore_memcachedshared');
    }

    /**
     * Check the server lines, and that at least one server answers, before the store is saved.
     *
     * @param array $data
     * @param array $files
     * @param array $errors Errors found so far.
     * @return array
     */
    protected function configuration_validation($data, $files, array $errors) {
        $newerrors = [];
        if (array_key_exists('servers', $errors) || trim((string) $data['servers']) === '') {
            return $newerrors;
        }
        foreach (preg_split('/\R/', trim($data['servers'])) as $line) {
            $line = trim($line);
            if ($line !== '' && !preg_match('/^[a-zA-Z0-9.\-]+(:\d{1,5}(:\d{1,3})?)?$/', $line)) {
                $newerrors['servers'] = get_string('serverinvalid', 'cachestore_memcachedshared', s($line));
                return $newerrors;
            }
        }
        if (!cachestore_memcachedshared::are_requirements_met()) {
            $newerrors['servers'] = get_string('noextension', 'cachestore_memcachedshared');
            return $newerrors;
        }
        $store = new cachestore_memcachedshared('validation', ['servers' => $data['servers']]);
        if (!$store->is_ready()) {
            $newerrors['servers'] = get_string('noserveranswered', 'cachestore_memcachedshared');
        }
        if ((int) ($data['lockwait'] ?? 0) < 0) {
            $newerrors['lockwait'] = get_string('err_numeric', 'form');
        }
        if ((int) ($data['locktimeout'] ?? 0) < 1) {
            $newerrors['locktimeout'] = get_string('err_numeric', 'form');
        }
        return $newerrors;
    }
}
