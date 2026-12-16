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

use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/oerexchange/tests/fixtures/fake_http_fetcher.php');
require_once($CFG->dirroot . '/local/oerexchange/tests/fixtures/fake_component_locator.php');
require_once($CFG->dirroot . '/local/oerexchange/tests/fixtures/allowlist_zip_builder.php');

/**
 * Refreshing an allowlisted plugin to its newest version (owner, 2026-12-16).
 *
 * An entry used to stay pinned to the release that was newest when it was
 * added. A refresh goes back to where it came from and takes what is there
 * now, leaving bake flags alone and never deleting a row.
 *
 * @package    local_oerexchange
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(refresher::class)]
#[CoversClass(origin::class)]
final class refresher_test extends \advanced_testcase {
    /** The address mod_thing is "published" at. */
    private const URL = 'https://example.org/mod_thing.zip';

    /** @var allowlist_zip_builder */
    private allowlist_zip_builder $builder;

    /** @var fake_http_fetcher */
    private fake_http_fetcher $fetcher;

    /** @var fake_component_locator */
    private fake_component_locator $locator;

    protected function setUp(): void {
        parent::setUp();

        $this->builder = new allowlist_zip_builder();
        $this->fetcher = new fake_http_fetcher();
        $this->locator = new fake_component_locator();
    }

    public function test_an_unchanged_plugin_is_reported_as_the_newest_and_not_rewritten(): void {
        $this->resetAfterTest();
        global $DB;

        $this->add('mod_thing', $this->builder->build('mod_thing', [], '[500, 502]'));
        $before = $DB->get_records('local_oerexchange_pluginallowlist', null, 'id');

        // The same package again, as a fresh download would give it.
        $result = $this->refresher()->refresh('mod_thing', make_request_directory(), true);

        $this->assertSame(refresh_result::UNCHANGED, $result->status);
        $this->assertStringContainsString('already the newest', $result->summary);
        $this->assertEquals($before, $DB->get_records('local_oerexchange_pluginallowlist', null, 'id'));
    }

    public function test_a_newer_release_is_taken_and_the_bake_flag_kept(): void {
        $this->resetAfterTest();
        global $DB;

        $this->add('mod_thing', $this->builder->build('mod_thing', [], '[500, 502]'));
        $DB->set_field('local_oerexchange_pluginallowlist', 'bake', 1, ['moodlebranch' => '5.2']);
        $this->publish('mod_thing', $this->builder->build('mod_thing', [], '[500, 502]', 2026080100));

        $result = $this->refresher()->refresh('mod_thing', make_request_directory(), true);

        $this->assertSame(refresh_result::UPDATED, $result->status);
        $this->assertSame('mod_thing 1.0.0 (2026070100) → 1.0.0 (2026080100)', $result->summary);
        $rows = $DB->get_records_menu('local_oerexchange_pluginallowlist', null, 'moodlebranch', 'moodlebranch, pluginversion');
        $this->assertSame(['5.0' => '2026080100', '5.2' => '2026080100'], $rows);
        $bake = $DB->get_records_menu('local_oerexchange_pluginallowlist', null, 'moodlebranch', 'moodlebranch, bake');
        $this->assertSame(['5.0' => '0', '5.2' => '1'], $bake);
        // The stored ZIP is the new one, and its hash is recorded with it.
        $row = $DB->get_record('local_oerexchange_pluginallowlist', ['moodlebranch' => '5.2']);
        $file = $this->stored_file($row);
        $this->assertSame($row->sha256, hash('sha256', $file->get_content()));
        $this->assertStringContainsString('2026080100', $this->version_php_in($file));
    }

    public function test_an_uploaded_plugin_cannot_be_refreshed_and_says_so(): void {
        $this->resetAfterTest();

        $this->add('mod_thing', $this->builder->build('mod_thing'), origin::UPLOAD, 'thing.zip');

        $result = $this->refresher()->refresh('mod_thing', make_request_directory(), true);

        $this->assertSame(refresh_result::NOT_REFRESHABLE, $result->status);
        $this->assertSame([], $this->fetcher->downloadcalls);
    }

    public function test_a_failure_is_a_result_not_an_exception(): void {
        // A bulk refresh runs one plugin after another; one broken address
        // must leave the rest to run.
        $this->resetAfterTest();
        global $DB;

        $this->add('mod_thing', $this->builder->build('mod_thing'));
        $this->add('local_other', $this->builder->build('local_other'), origin::URL, 'https://example.org/local_other.zip');
        $this->fetcher->statuses[self::URL] = 500;
        $this->publish('local_other', $this->builder->build('local_other', [], null, 2026080100));

        $refresher = $this->refresher();
        $first = $refresher->refresh('mod_thing', make_request_directory(), true);
        $second = $refresher->refresh('local_other', make_request_directory(), true);

        $this->assertSame(refresh_result::FAILED, $first->status);
        $this->assertStringContainsString('500', $first->summary);
        $this->assertSame(refresh_result::UPDATED, $second->status);
        $this->assertSame(
            ['2026070100'],
            array_values(array_unique($DB->get_fieldset(
                'local_oerexchange_pluginallowlist',
                'pluginversion',
                ['component' => 'mod_thing']
            )))
        );
    }

    public function test_a_branch_the_new_release_drops_is_kept_and_reported(): void {
        $this->resetAfterTest();
        global $DB;

        $this->add('mod_thing', $this->builder->build('mod_thing', [], '[500, 502]'));
        $this->publish('mod_thing', $this->builder->build('mod_thing', [], '[502, 502]', 2026080100));

        $result = $this->refresher()->refresh('mod_thing', make_request_directory(), true);

        $this->assertSame(refresh_result::UPDATED, $result->status);
        $rows = $DB->get_records_menu('local_oerexchange_pluginallowlist', null, 'moodlebranch', 'moodlebranch, pluginversion');
        $this->assertSame(['5.0' => '2026070100', '5.2' => '2026080100'], $rows);
        $this->assertStringContainsString('5.0', implode(' ', $result->details));
        $this->assertStringContainsString('kept', implode(' ', $result->details));
    }

    public function test_a_new_dependency_is_added_and_follows_the_plugins_bake_flag(): void {
        $this->resetAfterTest();
        global $DB;

        $this->add('mod_thing', $this->builder->build('mod_thing', [], '[500, 502]'));
        $DB->set_field('local_oerexchange_pluginallowlist', 'bake', 1, []);
        $this->locator->urls['local_helper'] = 'https://example.org/local_helper.zip';
        $this->fetcher->zips['https://example.org/local_helper.zip'] = file_get_contents($this->builder->build('local_helper'));
        $this->publish('mod_thing', $this->builder->build('mod_thing', ['local_helper' => 'any'], '[500, 502]', 2026080100));

        $result = $this->refresher()->refresh('mod_thing', make_request_directory(), true);

        $this->assertSame(refresh_result::UPDATED, $result->status);
        $helper = $DB->get_records('local_oerexchange_pluginallowlist', ['component' => 'local_helper']);
        $this->assertCount(2, $helper);
        foreach ($helper as $row) {
            $this->assertSame('1', (string) $row->bake);
            $this->assertSame(origin::DIRECTORY, $row->origintype);
            $this->assertSame('local_helper', $row->origin);
            $this->assertSame('local/helper', $row->installdir);
        }
    }

    public function test_without_managesandbox_a_new_dependency_lands_unbaked(): void {
        $this->resetAfterTest();
        global $DB;

        $this->add('mod_thing', $this->builder->build('mod_thing', [], '[500, 502]'));
        $DB->set_field('local_oerexchange_pluginallowlist', 'bake', 1, []);
        $this->locator->urls['local_helper'] = 'https://example.org/local_helper.zip';
        $this->fetcher->zips['https://example.org/local_helper.zip'] = file_get_contents($this->builder->build('local_helper'));
        $this->publish('mod_thing', $this->builder->build('mod_thing', ['local_helper' => 'any'], '[500, 502]', 2026080100));

        $this->refresher()->refresh('mod_thing', make_request_directory(), false);

        $this->assertSame(['0'], array_values(array_unique(
            $DB->get_fieldset('local_oerexchange_pluginallowlist', 'bake', ['component' => 'local_helper'])
        )));
        $this->assertSame(['1'], array_values(array_unique(
            $DB->get_fieldset('local_oerexchange_pluginallowlist', 'bake', ['component' => 'mod_thing'])
        )));
    }

    public function test_a_directory_dependency_is_refreshed_from_the_directory(): void {
        $this->resetAfterTest();
        global $DB;

        $this->add('local_helper', $this->builder->build('local_helper'), origin::DIRECTORY, 'local_helper');
        $this->locator->urls['local_helper'] = 'https://example.org/local_helper-2.zip';
        $this->fetcher->zips['https://example.org/local_helper-2.zip'] = file_get_contents(
            $this->builder->build('local_helper', [], null, 2026080100)
        );

        $result = $this->refresher()->refresh('local_helper', make_request_directory(), true);

        $this->assertSame(refresh_result::UPDATED, $result->status);
        $this->assertSame(['local_helper'], $this->locator->requested);
        $this->assertSame(['2026080100'], array_values(array_unique(
            $DB->get_fieldset('local_oerexchange_pluginallowlist', 'pluginversion', ['component' => 'local_helper'])
        )));
    }

    public function test_the_fingerprint_ignores_repacking(): void {
        // The stored ZIP is a repack, and two repacks of one package differ
        // byte for byte (each stamps its own extraction time).
        $this->resetAfterTest();

        $zip = $this->builder->build('mod_thing');
        $first = (new zip_inspector())->inspect($zip, make_request_directory());
        $this->waitForSecond();
        $second = (new zip_inspector())->inspect($zip, make_request_directory());

        $this->assertSame(refresher::fingerprint($first->zipfilepath), refresher::fingerprint($second->zipfilepath));
        $other = (new zip_inspector())->inspect($this->builder->build('mod_thing', [], null, 2026080100), make_request_directory());
        $this->assertNotSame(refresher::fingerprint($first->zipfilepath), refresher::fingerprint($other->zipfilepath));
    }

    public function test_an_existing_rows_origin_is_worked_out_from_its_sourceurl(): void {
        // The upgrade backfill: what each row's refresh will go back to.
        $this->assertSame(
            [origin::URL, 'https://github.com/ponlawat-w/moodle-local_accessibility'],
            origin::from_sourceurl(
                'https://api.github.com/repos/ponlawat-w/moodle-local_accessibility/zipball/v2.4.0-with-widgets',
                'local_accessibility'
            )
        );
        $codeload = 'https://codeload.github.com/danmarsden/moodle-mod_attendance/zip/refs/heads/MOODLE_501_STABLE';
        $this->assertSame([origin::URL, $codeload], origin::from_sourceurl($codeload, 'mod_attendance'));
        $this->assertSame(
            [origin::DIRECTORY, 'local_helper'],
            origin::from_sourceurl('https://moodle.org/plugins/download.php/123/local_helper.zip', 'local_helper')
        );
        $this->assertSame([origin::UPLOAD, 'thing.zip'], origin::from_sourceurl('thing.zip', 'mod_thing'));
        $this->assertFalse(origin::is_refreshable(origin::UPLOAD, 'thing.zip'));
        $this->assertTrue(origin::is_refreshable(origin::URL, 'https://github.com/o/r'));
    }

    /**
     * Put a plugin on the allowlist the way the page does, origin included.
     *
     * @param string $component
     * @param string $zip
     * @param string $origintype
     * @param string|null $origin defaults to self::URL
     */
    private function add(string $component, string $zip, string $origintype = origin::URL, ?string $origin = null): void {
        $origin ??= self::URL;
        if ($origintype === origin::URL) {
            $this->fetcher->zips[$origin] = file_get_contents($zip);
        }
        $meta = (new zip_inspector())->inspect($zip, make_request_directory(), $origin);
        $walker = new dependency_walker(new source_resolver($this->fetcher), new zip_inspector(), $this->locator, ['5.0', '5.2']);
        $ingestor = new ingestor();
        $ingestor->commit($ingestor->preview($walker->walk($meta, make_request_directory(), $origintype, $origin)), false);
    }

    /**
     * Serve a new package at mod_thing's (or another component's) address.
     *
     * @param string $component
     * @param string $zip
     */
    private function publish(string $component, string $zip): void {
        $url = $component === 'mod_thing' ? self::URL : 'https://example.org/' . $component . '.zip';
        $this->fetcher->zips[$url] = file_get_contents($zip);
    }

    /**
     * A refresher over the fakes, planning for 5.0 and 5.2.
     *
     * @return refresher
     */
    private function refresher(): refresher {
        return new refresher(new source_resolver($this->fetcher), new zip_inspector(), $this->locator, ['5.0', '5.2']);
    }

    /**
     * The ZIP stored for a row.
     *
     * @param \stdClass $row
     * @return \stored_file
     */
    private function stored_file(\stdClass $row): \stored_file {
        $files = get_file_storage()->get_area_files(
            \context_system::instance()->id,
            'local_oerexchange',
            'allowlist',
            $row->itemid,
            'id',
            false
        );
        $this->assertCount(1, $files);

        return reset($files);
    }

    /**
     * The version.php inside a stored ZIP.
     *
     * @param \stored_file $file
     * @return string
     */
    private function version_php_in(\stored_file $file): string {
        $dir = make_request_directory();
        $file->copy_content_to($dir . '/x.zip');
        get_file_packer('application/zip')->extract_to_pathname($dir . '/x.zip', $dir . '/x');

        return (string) file_get_contents($dir . '/x/thing/version.php');
    }
}
