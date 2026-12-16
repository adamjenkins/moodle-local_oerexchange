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
 * Where an allowlist entry came from, so a refresh can go back there.
 *
 * Stored as a type and a value on the entry's rows:
 *
 * - url: the address the admin pasted. A GitHub repository resolves to its
 *   newest release again; a direct ZIP address is fetched as it is.
 * - directory: a component looked up in the moodle.org plugins directory,
 *   which is how dependencies are found.
 * - upload: a file the admin uploaded. There is nowhere to check for a newer
 *   one, so such an entry cannot be refreshed.
 *
 * @package    local_oerexchange
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class origin {
    /** The admin pasted an address. */
    public const URL = 'url';

    /** Found by component name in the moodle.org plugins directory. */
    public const DIRECTORY = 'directory';

    /** Uploaded as a file. */
    public const UPLOAD = 'upload';

    /**
     * Work out an existing entry's origin from the address its ZIP came from.
     *
     * For rows written before origins were stored. sourceurl is the address
     * actually FETCHED, which is not always what the admin pasted:
     *
     * - api.github.com/repos/o/r/zipball/<tag> is what pasting the repository
     *   resolved to, so the origin is the repository and a refresh finds its
     *   newest release rather than the same tag again;
     * - a moodle.org download address was found by the component's name, so
     *   the origin is a directory lookup;
     * - anything that is not an https address is an uploaded file's name;
     * - every other address is kept as it is. A codeload branch snapshot
     *   (codeload.github.com/o/r/zip/refs/heads/main) therefore stays a branch
     *   snapshot, which a refresh re-downloads at that branch's head.
     *
     * @param string $sourceurl
     * @param string $component
     * @return array{0: string, 1: string} [type, value]
     */
    public static function from_sourceurl(string $sourceurl, string $component): array {
        $parts = parse_url($sourceurl);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($scheme !== 'https' || $host === '') {
            return [self::UPLOAD, $sourceurl];
        }

        $zipball = '#^/repos/([A-Za-z0-9._-]+)/([A-Za-z0-9._-]+)/zipball(/|$)#';
        if ($host === 'api.github.com' && preg_match($zipball, $parts['path'] ?? '', $m)) {
            return [self::URL, 'https://github.com/' . $m[1] . '/' . $m[2]];
        }

        if (($host === 'moodle.org' || $host === 'download.moodle.org') && $component !== '') {
            return [self::DIRECTORY, $component];
        }

        return [self::URL, $sourceurl];
    }

    /**
     * Whether an entry with this origin can be fetched again.
     *
     * @param string|null $type
     * @param string|null $value
     * @return bool
     */
    public static function is_refreshable(?string $type, ?string $value): bool {
        return ($type === self::URL || $type === self::DIRECTORY) && (string) $value !== '';
    }
}
