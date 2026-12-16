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

namespace local_oerexchange\local;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/oerexchange/lib.php');

/**
 * Screenshots on a resource (owner, 2026-12-16): up to ten, checked like the
 * cover image, served only to someone who may see the resource, and gone with
 * the resource.
 *
 * @package    local_oerexchange
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(screenshots::class)]
#[CoversFunction('local_oerexchange_pluginfile')]
final class screenshots_test extends \advanced_testcase {
    public function test_three_screenshots_are_kept_in_the_order_they_were_added(): void {
        $this->resetAfterTest();
        $author = $this->getDataGenerator()->create_user();
        $this->setUser($author);
        $resource = $this->make_resource(['creatorid' => $author->id]);

        $draft = $this->draft($author->id, ['c.png' => $this->png(), 'a.png' => $this->png(), 'b.png' => $this->png()]);

        $this->assertSame(3, screenshots::save_from_draft((int) $resource->id, $draft));
        $names = array_map(fn ($f) => $f->get_filename(), screenshots::files((int) $resource->id));
        $this->assertSame(['c.png', 'a.png', 'b.png'], $names);

        $html = screenshots::render($resource);
        $this->assertSame(3, substr_count($html, '<img'));
        $this->assertStringContainsString('alt="Screenshot 1 of Shared course"', $html);
        $this->assertStringContainsString('alt="Screenshot 3 of Shared course"', $html);
        $this->assertStringContainsString('/local_oerexchange/screenshots/' . $resource->id . '/c.png', $html);

        // The hooks the viewer (amd/src/screenshot_viewer.js) reads: the list,
        // and each link's position in page order.
        $this->assertStringContainsString('data-region="oerexchange-screenshots"', $html);
        $this->assertSame(1, preg_match_all('/data-index="0"/', $html));
        $this->assertSame(1, preg_match_all('/data-index="2"/', $html));
    }

    public function test_an_eleventh_screenshot_is_refused_and_nothing_is_saved(): void {
        $this->resetAfterTest();
        $author = $this->getDataGenerator()->create_user();
        $this->setUser($author);
        $resource = $this->make_resource(['creatorid' => $author->id]);

        $files = [];
        for ($i = 1; $i <= 11; $i++) {
            $files["shot{$i}.png"] = $this->png();
        }

        try {
            screenshots::save_from_draft((int) $resource->id, $this->draft($author->id, $files));
            $this->fail('eleven screenshots were accepted');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_toomanyscreenshots', $e->errorcode);
        }
        $this->assertSame([], screenshots::files((int) $resource->id));
    }

    public function test_a_file_that_is_not_an_image_is_refused(): void {
        $this->resetAfterTest();
        $author = $this->getDataGenerator()->create_user();
        $this->setUser($author);
        $resource = $this->make_resource(['creatorid' => $author->id]);

        $draft = $this->draft($author->id, ['ok.png' => $this->png(), 'evil.png' => '<html><script>alert(1)</script></html>']);

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('error_thumbnailnotanimage', 'local_oerexchange'));
        screenshots::save_from_draft((int) $resource->id, $draft);
    }

    public function test_a_resource_nobody_else_may_see_does_not_serve_its_screenshots(): void {
        $this->resetAfterTest();
        $author = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $context = \context_system::instance();

        foreach (['hidden', 'pending', 'deleted'] as $status) {
            $resource = $this->make_resource(['creatorid' => $author->id, 'status' => $status]);
            get_file_storage()->create_file_from_string([
                'contextid' => $context->id,
                'component' => 'local_oerexchange',
                'filearea' => screenshots::FILEAREA,
                'itemid' => $resource->id,
                'filepath' => '/',
                'filename' => 'shot.png',
            ], $this->png());

            foreach ([$other, null] as $viewer) {
                $viewer ? $this->setUser($viewer) : $this->setUser(null);
                $this->assertFalse(
                    resource_manager::user_can_view_resource($resource, $viewer ? (int) $viewer->id : 0),
                    "the page itself is hidden for a {$status} resource"
                );
                $this->assertFalse(
                    local_oerexchange_pluginfile(null, null, $context, screenshots::FILEAREA, [$resource->id, 'shot.png'], false),
                    "a {$status} resource's screenshot was served to " . ($viewer ? 'another user' : 'a visitor')
                );
            }
        }
    }

    public function test_deleting_the_resource_deletes_its_screenshots(): void {
        $this->resetAfterTest();
        $author = $this->getDataGenerator()->create_user();
        $this->setUser($author);
        $resource = $this->make_resource(['creatorid' => $author->id]);
        screenshots::save_from_draft((int) $resource->id, $this->draft($author->id, ['a.png' => $this->png()]));

        profile_manager::delete_creator_resource($resource);

        $this->assertSame([], screenshots::files((int) $resource->id));
    }

    public function test_no_screenshots_render_nothing(): void {
        $this->resetAfterTest();

        $this->assertSame('', screenshots::render($this->make_resource()));
    }

    /**
     * Insert a published resource row.
     *
     * @param array $overrides
     * @return \stdClass
     */
    private function make_resource(array $overrides = []): \stdClass {
        global $DB;
        $now = time();
        $record = (object) array_merge([
            'type' => 'course', 'title' => 'Shared course', 'summary' => '', 'summaryformat' => FORMAT_HTML,
            'language' => 'en', 'tags' => '', 'licenseshortname' => 'cc-4.0',
            'activitytype' => null, 'dataresourcetype' => null, 'courseformat' => null,
            'creatorid' => 0, 'siteid' => null, 'status' => 'published',
            'downloadcount' => 0, 'importcount' => 0, 'forkedfromid' => null,
            'trydisabled' => 0, 'trydisabledreason' => null,
            'timeshared' => $now, 'timemodified' => $now, 'timefresh' => $now, 'stalenotifiedtime' => 0,
            'modhiddentime' => 0, 'modhiddenby' => 0, 'modhiddenversionid' => null,
        ], $overrides);
        $id = $DB->insert_record('local_oerexchange_resources', $record);

        return $DB->get_record('local_oerexchange_resources', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * A draft area holding the given files, added in the order given.
     *
     * @param int $userid
     * @param string[] $files filename => content
     * @return int draft itemid
     */
    private function draft(int $userid, array $files): int {
        $draftitemid = file_get_unused_draft_itemid();
        foreach ($files as $filename => $content) {
            get_file_storage()->create_file_from_string([
                'contextid' => \context_user::instance($userid)->id,
                'component' => 'user',
                'filearea' => 'draft',
                'itemid' => $draftitemid,
                'filepath' => '/',
                'filename' => $filename,
            ], $content);
        }

        return $draftitemid;
    }

    /**
     * A real, tiny PNG.
     *
     * @return string
     */
    private function png(): string {
        $image = imagecreatetruecolor(8, 8);
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }
}
