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

use PHPUnit\Framework\Attributes\CoversFunction;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/upgradelib.php');
require_once($CFG->dirroot . '/local/oerexchange/db/upgrade.php');

/**
 * The 2026121600 upgrade step fills in origin and install folder for rows
 * written before those columns existed, so they can be refreshed and baked.
 *
 * @package    local_oerexchange
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('xmldb_local_oerexchange_upgrade')]
final class upgrade_origin_backfill_test extends \advanced_testcase {
    public function test_existing_rows_get_an_origin_and_a_folder(): void {
        $this->resetAfterTest();
        global $DB;

        $repo = 'ponlawat-w/moodle-local_accessibility';
        $zipball = $this->row('local', 'accessibility', 'https://api.github.com/repos/' . $repo . '/zipball/v2.4.0');
        $snapshot = 'https://codeload.github.com/adamjenkins/moodle-mod_quizquest/zip/refs/heads/main';
        $codeload = $this->row('mod', 'quizquest', $snapshot);
        $upload = $this->row('block', 'thing', 'thing.zip');
        $orphan = $this->row('oerxsub', 'rooms', 'https://example.org/oerxsub_rooms.zip');
        // Already filled in: a re-run must leave it alone.
        $done = $this->row('local', 'done', 'https://example.org/local_done.zip', origin::DIRECTORY, 'local_done', 'local/done');

        // The test database is already at the new version, so the step's
        // closing savepoint would refuse as a downgrade: put the stored
        // version back to where a site about to run it sits.
        set_config('version', 2026110600, 'local_oerexchange');
        xmldb_local_oerexchange_upgrade(2026110600);

        $get = fn (int $id) => $DB->get_record('local_oerexchange_pluginallowlist', ['id' => $id]);
        $this->assertSame(
            [origin::URL, 'https://github.com/' . $repo, 'local/accessibility'],
            $this->triple($get($zipball))
        );
        $this->assertSame([origin::URL, $snapshot, 'mod/quizquest'], $this->triple($get($codeload)));
        $this->assertSame([origin::UPLOAD, 'thing.zip', 'blocks/thing'], $this->triple($get($upload)));
        // A sub-plugin of a parent this site lacks has no folder to fill in.
        $this->assertSame([origin::URL, 'https://example.org/oerxsub_rooms.zip', null], $this->triple($get($orphan)));
        $this->assertSame([origin::DIRECTORY, 'local_done', 'local/done'], $this->triple($get($done)));
    }

    /**
     * Insert a row as it stood before 2026121600.
     *
     * @param string $type
     * @param string $name
     * @param string $sourceurl
     * @param string|null $origintype
     * @param string|null $origin
     * @param string|null $installdir
     * @return int
     */
    private function row(
        string $type,
        string $name,
        string $sourceurl,
        ?string $origintype = null,
        ?string $origin = null,
        ?string $installdir = null
    ): int {
        global $DB;

        return (int) $DB->insert_record('local_oerexchange_pluginallowlist', (object) [
            'plugintype' => $type,
            'pluginname' => $name,
            'component' => $type . '_' . $name,
            'moodlebranch' => '5.2',
            'sourceurl' => $sourceurl,
            'status' => 'active',
            'bake' => 0,
            'origintype' => $origintype,
            'origin' => $origin,
            'installdir' => $installdir,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Origin type, origin and folder of a row.
     *
     * @param \stdClass $row
     * @return array
     */
    private function triple(\stdClass $row): array {
        return [$row->origintype, $row->origin, $row->installdir];
    }
}
