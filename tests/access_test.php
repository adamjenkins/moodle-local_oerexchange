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

namespace local_oerexchange;

use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * Tests for the capability definitions in db/access.php and the strings they and db/caches.php need.
 *
 * @package    local_oerexchange
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class access_test extends \advanced_testcase {
    /**
     * Sharing stays open to signed-in users by default, and closed to guests.
     */
    public function test_the_share_capability_defaults(): void {
        $this->resetAfterTest();
        $system = \context_system::instance();

        $this->assertSame(RISK_SPAM, (int) get_capability_info('local/oerexchange:share')->riskbitmask);
        $this->assertTrue(has_capability('local/oerexchange:share', $system, $this->getDataGenerator()->create_user()));
        $this->assertFalse(has_capability('local/oerexchange:share', $system, guest_user()));
    }

    /**
     * Core reads these keys by name, so nothing in the plugin's own code would notice one missing.
     */
    public function test_the_strings_core_looks_up_exist(): void {
        $strings = get_string_manager();

        $this->assertTrue($strings->string_exists('cachedef_sandboxbundlestamp', 'local_oerexchange'));
        $this->assertTrue($strings->string_exists('oerexchange:share', 'local_oerexchange'));
    }
}
