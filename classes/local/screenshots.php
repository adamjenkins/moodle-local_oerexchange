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

/**
 * Screenshots of a resource: up to ten images its editors add on the Exchange
 * site, shown on resource.php under the Try it button (owner, 2026-12-16).
 *
 * Stored like the cover image: component local_oerexchange, filearea
 * 'screenshots', itemid = resourceid, system context. They are checked with
 * the cover's own rule (cover_image::check_image()), and
 * local_oerexchange_pluginfile() serves them behind the resource's own view
 * gate. They are site-only metadata: no web service carries them, and a
 * client site never sends them.
 *
 * Shown in upload order: the file manager they are edited through has no way
 * to reorder files, and a file it keeps on a later save keeps its id. No
 * captions either, since the file manager has no per-file field for one;
 * each image's alt text is "Screenshot N of <title>".
 *
 * @package    local_oerexchange
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class screenshots {
    /** @var string The file area. */
    const FILEAREA = 'screenshots';

    /** @var int Most screenshots one resource may hold. */
    const MAX_FILES = 10;

    /**
     * File manager options, for the edit form and its draft area alike.
     *
     * @return array
     */
    public static function options(): array {
        return [
            'subdirs' => 0,
            'maxfiles' => self::MAX_FILES,
            'maxbytes' => cover_image::MAX_BYTES,
            'accepted_types' => ['.png', '.jpg', '.jpeg', '.gif', '.webp'],
        ];
    }

    /**
     * Refuse a draft area that may not become a resource's screenshots.
     *
     * Every file must sit at the root (the draft itemid is client-supplied and
     * the draft AJAX can make folders, whose files file_save_draft_area_files()
     * would skip while this check looked at them, as cover_image explains),
     * there may be at most MAX_FILES, and each must pass the cover's image check.
     *
     * @param int $draftitemid
     * @throws \moodle_exception
     */
    public static function check_draft(int $draftitemid): void {
        global $USER;

        $files = get_file_storage()->get_area_files(
            \context_user::instance((int) $USER->id)->id,
            'user',
            'draft',
            $draftitemid,
            'id',
            false
        );
        if (count($files) > self::MAX_FILES) {
            throw new \moodle_exception('error_toomanyscreenshots', 'local_oerexchange', '', self::MAX_FILES);
        }
        foreach ($files as $file) {
            if ($file->get_filepath() !== '/') {
                throw new \moodle_exception('error_thumbnailnotanimage', 'local_oerexchange');
            }
            cover_image::check_image($file);
        }
    }

    /**
     * Make a draft area the resource's screenshots. An empty draft area removes
     * them all: the form prefills the manager with the current ones.
     *
     * @param int $resourceid
     * @param int $draftitemid
     * @return int how many screenshots the resource now has
     * @throws \moodle_exception if any file is not acceptable; nothing is saved then
     */
    public static function save_from_draft(int $resourceid, int $draftitemid): int {
        self::check_draft($draftitemid);

        file_save_draft_area_files(
            $draftitemid,
            \context_system::instance()->id,
            'local_oerexchange',
            self::FILEAREA,
            $resourceid,
            self::options()
        );

        return count(self::files($resourceid));
    }

    /**
     * A resource's screenshots, in the order they were added.
     *
     * @param int $resourceid
     * @return \stored_file[]
     */
    public static function files(int $resourceid): array {
        return array_values(get_file_storage()->get_area_files(
            \context_system::instance()->id,
            'local_oerexchange',
            self::FILEAREA,
            $resourceid,
            'id',
            false
        ));
    }

    /**
     * Delete a resource's screenshots.
     *
     * @param int $resourceid
     */
    public static function delete(int $resourceid): void {
        get_file_storage()->delete_area_files(
            \context_system::instance()->id,
            'local_oerexchange',
            self::FILEAREA,
            $resourceid
        );
    }

    /**
     * The row of screenshot thumbnails for resource.php, or '' when there are none.
     *
     * Each thumbnail is a plain link to the full-size image: it works without
     * scripting, is reachable by keyboard, and its name is the image's alt text.
     * With scripting, local_oerexchange/screenshot_viewer opens the images in a
     * viewer instead (owner, 2026-12-17).
     *
     * @param \stdClass $resource
     * @return string HTML
     */
    public static function render(\stdClass $resource): string {
        global $OUTPUT, $PAGE;

        $files = self::files((int) $resource->id);
        if (!$files) {
            return '';
        }

        // Plain text for the alt attribute: html_writer escapes it itself
        // (see the cover image on resource.php for why it is decoded here).
        $title = html_entity_decode(
            format_string($resource->title, true, ['context' => \context_system::instance()]),
            ENT_QUOTES,
            'UTF-8'
        );

        $items = '';
        foreach ($files as $index => $file) {
            $url = \moodle_url::make_pluginfile_url(
                $file->get_contextid(),
                'local_oerexchange',
                self::FILEAREA,
                (int) $resource->id,
                $file->get_filepath(),
                $file->get_filename()
            );
            $img = \html_writer::empty_tag('img', [
                'src' => $url->out(false),
                'alt' => get_string('screenshotalt', 'local_oerexchange', (object) [
                    'n' => $index + 1,
                    'title' => $title,
                ]),
                'class' => 'local-oerexchange-screenshot-img',
                'loading' => 'lazy',
            ]);
            $items .= \html_writer::tag(
                'li',
                \html_writer::link($url, $img, [
                    'class' => 'local-oerexchange-screenshot d-block',
                    'data-index' => $index,
                ]),
                ['class' => 'local-oerexchange-screenshots-item']
            );
        }

        $PAGE->requires->js_call_amd('local_oerexchange/screenshot_viewer', 'init');

        return \html_writer::tag(
            'section',
            $OUTPUT->heading(get_string('screenshotsheading', 'local_oerexchange'), 4)
                . \html_writer::tag('ul', $items, [
                    'class' => 'local-oerexchange-screenshots list-unstyled',
                    'data-region' => 'oerexchange-screenshots',
                ]),
            ['class' => 'mb-4']
        );
    }
}
