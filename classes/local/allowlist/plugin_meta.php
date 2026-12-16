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

namespace local_oerexchange\local\allowlist;

/**
 * Everything read out of a candidate plugin's ZIP.
 *
 * This is the whole point of the feature: every field here used to be typed
 * in by hand on the allowlist form, or (for dependencies) not captured at all.
 *
 * @package    local_oerexchange
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class plugin_meta {
    /**
     * Constructor.
     *
     * @param string $component frankenstyle name, e.g. 'mod_quizquest'
     * @param string $plugintype e.g. 'mod'
     * @param string $pluginname e.g. 'quizquest'
     * @param int|null $version $plugin->version
     * @param string|null $release $plugin->release, for display
     * @param int|null $requires minimum core version
     * @param int[]|null $supported declared branch range
     * @param int|null $incompatible first incompatible branch
     * @param array $dependencies component => version
     * @param string $zipfilepath a ZIP whose single root directory is
     *                            $pluginname, ready to mirror
     * @param string[] $warnings human-readable validator complaints
     * @param string $sourceurl the URL the package was actually fetched from
     * @param string[] $subplugintypes sub-plugin types this plugin
     *                                             declares, type => folder inside it
     * @param int[] $bundled sub-plugins shipped inside this
     *                                       ZIP, component => $plugin->version
     * @param bool $typeknown false when this Moodle does not know the plugin's
     *                        type, as for any sub-plugin of a parent it lacks
     */
    public function __construct(
        /** @var string frankenstyle name */
        public readonly string $component,
        /** @var string plugin type, e.g. 'mod' */
        public readonly string $plugintype,
        /** @var string plugin name without its type prefix */
        public readonly string $pluginname,
        /** @var int|null $plugin->version */
        public readonly ?int $version,
        /** @var string|null $plugin->release */
        public readonly ?string $release,
        /** @var int|null minimum core version */
        public readonly ?int $requires,
        /** @var int[]|null declared branch range */
        public readonly ?array $supported,
        /** @var int|null first incompatible branch */
        public readonly ?int $incompatible,
        /** @var array<string, int|string> declared dependencies */
        public readonly array $dependencies,
        /** @var string path to a root-normalised ZIP */
        public readonly string $zipfilepath,
        /** @var string[] validator warnings worth showing the admin */
        public readonly array $warnings,
        /**
         * @var string where the package came from. Stored on the allowlist
         * entry and re-downloaded from by the sandbox build machine, so it
         * has to be the URL actually fetched rather than a friendlier
         * address the admin happened to paste.
         */
        public readonly string $sourceurl = '',
        /** @var array<string, string> declared sub-plugin types, type => folder inside this plugin */
        public readonly array $subplugintypes = [],
        /** @var array<string, int|null> bundled sub-plugins, component => version */
        public readonly array $bundled = [],
        /** @var bool whether this Moodle knows the plugin's type */
        public readonly bool $typeknown = true,
    ) {
    }

    /**
     * The branches this plugin should be allowlisted for.
     *
     * @param string[]|null $deployed defaults to the deployed sandbox set
     * @param bool $ignoredeclared disregard the plugin's own supported range
     *                             and minimum version
     * @return branch_selection
     */
    public function branches(?array $deployed = null, bool $ignoredeclared = false): branch_selection {
        return branch_mapper::branches_for(
            $this->supported,
            $this->requires,
            $this->incompatible,
            $deployed,
            $ignoredeclared
        );
    }

    /**
     * Plain data for the plan file: scalars and arrays only.
     *
     * @return array
     */
    public function to_array(): array {
        return [
            'component' => $this->component,
            'plugintype' => $this->plugintype,
            'pluginname' => $this->pluginname,
            'version' => $this->version,
            'release' => $this->release,
            'requires' => $this->requires,
            'supported' => $this->supported,
            'incompatible' => $this->incompatible,
            'dependencies' => $this->dependencies,
            'zipfilepath' => $this->zipfilepath,
            'warnings' => $this->warnings,
            'sourceurl' => $this->sourceurl,
            'subplugintypes' => $this->subplugintypes,
            'bundled' => $this->bundled,
            'typeknown' => $this->typeknown,
        ];
    }

    /**
     * Rebuild from {@see self::to_array()}.
     *
     * @param array $data
     * @return self
     * @throws \coding_exception when a required field is missing
     */
    public static function from_array(array $data): self {
        $required = [
            'component', 'plugintype', 'pluginname', 'version', 'release', 'requires', 'supported',
            'incompatible', 'dependencies', 'zipfilepath', 'warnings',
        ];
        foreach ($required as $key) {
            if (!array_key_exists($key, $data)) {
                throw new \coding_exception('Plan data lacks ' . $key);
            }
        }

        return new self(
            (string) $data['component'],
            (string) $data['plugintype'],
            (string) $data['pluginname'],
            $data['version'],
            $data['release'],
            $data['requires'],
            $data['supported'],
            $data['incompatible'],
            (array) $data['dependencies'],
            (string) $data['zipfilepath'],
            (array) $data['warnings'],
            (string) ($data['sourceurl'] ?? ''),
            (array) ($data['subplugintypes'] ?? []),
            (array) ($data['bundled'] ?? []),
            (bool) ($data['typeknown'] ?? true),
        );
    }
}
