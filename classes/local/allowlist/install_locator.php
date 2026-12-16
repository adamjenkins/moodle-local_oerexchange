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
 * Which folder of the Moodle tree a plugin installs into.
 *
 * The sandbox bake writes each ZIP into a folder under the web root, so every
 * baked plugin needs one. A standard type's folder is core's
 * (core_component::get_plugin_types(), made relative to $CFG->dirroot, which
 * is the public/ web root from Moodle 5.1). A sub-plugin type's folder is
 * declared by its parent in db/subplugins.json, so it is known only once the
 * parent is: from a parent on the allowlist or one in the same plan. The
 * type name alone never says where it goes (vrroomenv lives in
 * mod/vrroom/environment).
 *
 * @package    local_oerexchange
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class install_locator {
    /**
     * Constructor.
     *
     * @param array<string, string> $typeroots plugin type => folder of that
     *                                         type, relative to the web root
     */
    public function __construct(
        /** @var array<string, string> type => folder relative to the web root */
        private readonly array $typeroots = [],
    ) {
    }

    /**
     * The types this Moodle knows, with their folders.
     *
     * @return self
     */
    public static function from_core(): self {
        global $CFG;

        $prefix = rtrim($CFG->dirroot, '/') . '/';
        $roots = [];
        foreach (\core_component::get_plugin_types() as $type => $fulldir) {
            if (str_starts_with($fulldir, $prefix)) {
                $roots[$type] = substr($fulldir, strlen($prefix));
            }
        }

        return new self($roots);
    }

    /**
     * Add the sub-plugin types a parent declares.
     *
     * A type already known keeps its folder: core's word, or the first parent
     * to declare it, wins over a later declaration.
     *
     * @param string $parentdir the parent's own folder, e.g. mod/vrroom
     * @param array<string, string> $subplugintypes type => folder inside the parent
     * @return self
     */
    public function with_parent(string $parentdir, array $subplugintypes): self {
        $roots = $this->typeroots;
        foreach ($subplugintypes as $type => $relative) {
            if (!isset($roots[$type])) {
                $roots[$type] = $parentdir . '/' . $relative;
            }
        }

        return new self($roots);
    }

    /**
     * Whether a type's folder is known.
     *
     * @param string $type
     * @return bool
     */
    public function knows(string $type): bool {
        return isset($this->typeroots[$type]);
    }

    /**
     * The folder a plugin installs into.
     *
     * @param string $type e.g. vrroomruntime
     * @param string $name e.g. companion
     * @return string|null e.g. mod/vrroom/runtime/companion; null when no one
     *                     has said where this type lives
     */
    public function dir_for(string $type, string $name): ?string {
        if (!isset($this->typeroots[$type])) {
            return null;
        }

        $dir = $this->typeroots[$type] . '/' . $name;

        return self::is_safe_dir($dir) ? $dir : null;
    }

    /**
     * Whether a folder is a plain relative path the bake will accept.
     *
     * Lower-case letters, digits and underscores in each segment, nothing
     * else: no "..", no leading slash. The same rule oer-sandbox applies before
     * writing anywhere, checked here too so a bad declaration is refused when
     * the plugin is added rather than when the bundle is built.
     *
     * @param string $dir
     * @return bool
     */
    public static function is_safe_dir(string $dir): bool {
        return (bool) preg_match('#^[a-z0-9_]+(/[a-z0-9_]+)*$#', $dir);
    }
}
