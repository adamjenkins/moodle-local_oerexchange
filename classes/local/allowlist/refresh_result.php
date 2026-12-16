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
 * What refreshing one allowlisted plugin did.
 *
 * @package    local_oerexchange
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class refresh_result {
    /** A newer package was found and written. */
    public const UPDATED = 'updated';

    /** The package at its origin is the one already stored. */
    public const UNCHANGED = 'unchanged';

    /** Uploaded as a file: there is nowhere to look for a newer one. */
    public const NOT_REFRESHABLE = 'notrefreshable';

    /** Something went wrong; nothing was written for this plugin. */
    public const FAILED = 'failed';

    /**
     * Constructor.
     *
     * @param string $component
     * @param string $status one of the constants above
     * @param string $summary one line for the admin, plain text
     * @param string[] $details further lines, plain text
     */
    public function __construct(
        /** @var string frankenstyle name */
        public readonly string $component,
        /** @var string one of the constants above */
        public readonly string $status,
        /** @var string one line for the admin, plain text */
        public readonly string $summary,
        /** @var string[] further lines, plain text */
        public readonly array $details = [],
    ) {
    }
}
