<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Test fixture: builds real plugin ZIPs for allowlist ingest tests.
 *
 * @package    local_oerexchange
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_oerexchange\local\allowlist;

/**
 * Builds genuine plugin ZIPs on disk.
 *
 * Real archives rather than mocks, because the code under test reads them
 * with core's own packer and validator — a mocked package would prove nothing
 * about whether a real one survives the round trip.
 *
 * @package    local_oerexchange
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class allowlist_zip_builder {
    /**
     * Build a plugin ZIP.
     *
     * @param string $component frankenstyle name, e.g. 'local_helper'
     * @param array $dependencies $plugin->dependencies
     * @param string|null $supported array literal for $plugin->supported,
     *                               e.g. '[500, 502]'; omitted when null
     * @param int $version $plugin->version
     * @return string full path to the ZIP
     */
    public function build(
        string $component,
        array $dependencies = [],
        ?string $supported = null,
        int $version = 2026070100,
    ): string {
        return $this->build_parent($component, [], [], $dependencies, $supported, $version);
    }

    /**
     * Build a plugin ZIP that declares sub-plugin types and bundles some of them.
     *
     * The shape of mod_vrroom: a db/subplugins.json naming each type and the
     * folder it lives in, and finished sub-plugins shipped inside the
     * parent's own package.
     *
     * @param string $component frankenstyle name of the parent
     * @param array $subplugintypes type => folder relative to the plugin, as in
     *                              subplugins.json's "subplugintypes"
     * @param array $bundled sub-plugin component => $plugin->version, each
     *                       placed in its type's folder
     * @param array $dependencies $plugin->dependencies
     * @param string|null $supported array literal for $plugin->supported
     * @param int $version $plugin->version
     * @return string full path to the ZIP
     */
    public function build_parent(
        string $component,
        array $subplugintypes,
        array $bundled = [],
        array $dependencies = [],
        ?string $supported = null,
        int $version = 2026070100,
    ): string {
        [, $name] = \core_component::normalize_component($component);

        $dir = make_request_directory();
        $staging = $dir . '/' . $name;
        mkdir($staging, 0777, true);
        file_put_contents($staging . '/version.php', $this->version_php($component, $dependencies, $supported, $version));
        $this->lang_file($staging, $component);

        if ($subplugintypes !== []) {
            mkdir($staging . '/db', 0777, true);
            file_put_contents($staging . '/db/subplugins.json', json_encode(['subplugintypes' => $subplugintypes]));
        }
        foreach ($bundled as $subcomponent => $subversion) {
            [$subtype, $subname] = \core_component::normalize_component($subcomponent);
            $subdir = $staging . '/' . $subplugintypes[$subtype] . '/' . $subname;
            mkdir($subdir, 0777, true);
            file_put_contents($subdir . '/version.php', $this->version_php($subcomponent, [], $supported, $subversion));
            $this->lang_file($subdir, $subcomponent);
        }

        $zip = $dir . '/' . $name . '.zip';
        get_file_packer('application/zip')->archive_to_pathname([$name => $staging], $zip);

        return $zip;
    }

    /**
     * Give a test plugin the language file core's validator requires.
     *
     * Without one the validator stops at the missing file and never reaches
     * its later checks (the plugin type among them), so a package that real
     * plugins would trip over passes here unnoticed.
     *
     * @param string $dir the plugin's folder
     * @param string $component
     */
    private function lang_file(string $dir, string $component): void {
        [$type] = \core_component::normalize_component($component);
        $file = $type === 'mod' ? substr($component, 4) : $component;
        mkdir($dir . '/lang/en', 0777, true);
        file_put_contents($dir . '/lang/en/' . $file . '.php', "<?php\n\$string['pluginname'] = 'Test plugin';\n");
    }

    /**
     * The version.php of a test plugin.
     *
     * @param string $component
     * @param array $dependencies
     * @param string|null $supported
     * @param int $version
     * @return string
     */
    private function version_php(string $component, array $dependencies, ?string $supported, int $version): string {
        $lines = [
            '<?php',
            "\$plugin->component = '{$component}';",
            "\$plugin->version = {$version};",
            '$plugin->requires = 2025041400;',
            "\$plugin->release = '1.0.0';",
        ];

        if ($supported !== null) {
            $lines[] = "\$plugin->supported = {$supported};";
        }

        if ($dependencies !== []) {
            $pairs = [];
            foreach ($dependencies as $dependency => $required) {
                $value = is_int($required) ? (string) $required : "'" . $required . "'";
                $pairs[] = "    '{$dependency}' => {$value},";
            }
            $lines[] = '$plugin->dependencies = [';
            $lines = array_merge($lines, $pairs);
            $lines[] = '];';
        }

        return implode("\n", $lines) . "\n";
    }
}
