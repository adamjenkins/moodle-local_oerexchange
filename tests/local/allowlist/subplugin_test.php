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
use local_oerexchange\local\sandbox\config;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/oerexchange/tests/fixtures/fake_http_fetcher.php');
require_once($CFG->dirroot . '/local/oerexchange/tests/fixtures/fake_component_locator.php');
require_once($CFG->dirroot . '/local/oerexchange/tests/fixtures/allowlist_zip_builder.php');

/**
 * Sub-plugins on the sandbox allowlist (the owner's report, 2026-12-16).
 *
 * Adding the VR plugins failed three ways: a sub-plugin's type was "unknown"
 * and nothing recorded which folder it installs into, so the bake could not
 * place it; a sub-plugin shipped inside its parent's ZIP was reported as an
 * unresolved dependency; and a dependency already on the allowlist was looked
 * for only in the moodle.org directory. The fixture is mod_vrroom's shape:
 * mod_oerxparent declares the sub-plugin type oerxsub in folder "sub" and
 * bundles oerxsub_builtin; oerxsub_rooms is a separate package.
 *
 * @package    local_oerexchange
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(dependency_walker::class)]
#[CoversClass(ingestor::class)]
#[CoversClass(zip_inspector::class)]
#[CoversClass(config::class)]
#[CoversClass(install_locator::class)]
final class subplugin_test extends \advanced_testcase {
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

    public function test_a_dependency_bundled_inside_a_planned_parent_is_not_unresolved(): void {
        // The case of local_vravatar: it needs vrroomruntime_builtin, which is not
        // published anywhere on its own because it ships inside mod_vrroom.
        // Listed first on purpose, so it is met before the parent is read.
        $this->resetAfterTest();

        $this->publish_parent();
        $root = $this->inspect($this->builder->build('local_oerxavatar', [
            'oerxsub_builtin' => 'any',
            'mod_oerxparent' => 'any',
        ]));

        $plan = $this->walker()->walk($root, make_request_directory());

        $this->assertSame([], $this->components($plan->unresolved()));
        $builtin = $this->entry($plan, 'oerxsub_builtin');
        $this->assertSame('provided', $builtin->action);
        $this->assertFalse($builtin->is_writable());
    }

    public function test_a_dependency_already_on_the_allowlist_is_not_unresolved(): void {
        // The parent (mod_vrroom) was on the allowlist, yet every plugin needing it was
        // told it is "not published in the Moodle plugins directory".
        $this->resetAfterTest();

        $this->allowlist_row('mod', 'oerxparent', 'mod/oerxparent');
        $root = $this->inspect($this->builder->build('oerxsub_rooms', ['mod_oerxparent' => 'any']));

        $plan = (new ingestor())->preview($this->walker()->walk($root, make_request_directory()));

        $this->assertSame([], $this->components($plan->unresolved()));
        $this->assertSame('provided', $this->entry($plan, 'mod_oerxparent')->action);
    }

    public function test_a_dependency_on_the_allowlist_is_not_downloaded_again(): void {
        // Satisfied means satisfied: no directory lookup, no download, and
        // the allowlisted copy is not quietly re-pinned by someone else's add.
        $this->resetAfterTest();

        $this->publish_parent();
        $root = $this->inspect($this->builder->build('oerxsub_rooms', ['mod_oerxparent' => 'any']));
        $walker = new dependency_walker(
            new source_resolver($this->fetcher),
            new zip_inspector(),
            $this->locator,
            ['5.0', '5.2'],
            false,
            ['mod_oerxparent' => 'mod_oerxparent'],
        );

        $plan = $walker->walk($root, make_request_directory());

        $this->assertSame([], $this->locator->requested);
        $this->assertSame('provided', $this->entry($plan, 'mod_oerxparent')->action);
    }

    public function test_a_subplugin_type_its_parent_declares_is_not_called_unknown(): void {
        $this->resetAfterTest();

        $this->publish_parent();
        $root = $this->inspect($this->builder->build('oerxsub_rooms', ['mod_oerxparent' => 'any']));

        $plan = (new ingestor())->preview($this->walker()->walk($root, make_request_directory()));

        $unknown = get_string('validationmsg_unknowntype', 'core_plugin');
        foreach ($this->entry($plan, 'oerxsub_rooms')->messages as $message) {
            $this->assertStringNotContainsString($unknown, $message);
        }
    }

    public function test_each_row_records_the_folder_it_installs_into(): void {
        // The bake installs a ZIP into a folder of the Moodle tree. For a
        // sub-plugin that folder comes from its parent's db/subplugins.json,
        // never from its type name.
        $this->resetAfterTest();
        global $DB;

        $this->publish_parent();
        $root = $this->inspect($this->builder->build('oerxsub_rooms', ['mod_oerxparent' => 'any']));
        $ingestor = new ingestor();

        $ingestor->commit($ingestor->preview($this->walker()->walk($root, make_request_directory())), true);

        $dirs = [];
        foreach ($DB->get_records('local_oerexchange_pluginallowlist', ['moodlebranch' => '5.2'], 'component') as $row) {
            $dirs[$row->component] = $row->installdir ?? null;
        }
        $this->assertSame(
            ['mod_oerxparent' => 'mod/oerxparent', 'oerxsub_rooms' => 'mod/oerxparent/sub/rooms'],
            $dirs
        );
    }

    public function test_a_subplugin_whose_parent_is_known_nowhere_is_not_written(): void {
        // Nothing says where it goes, so writing it would only move the
        // failure to the bake ("unknown Moodle plugin type").
        $this->resetAfterTest();

        $root = $this->inspect($this->builder->build('oerxsub_orphan', []));

        $plan = (new ingestor())->preview($this->walker()->walk($root, make_request_directory()));

        $this->assertFalse($plan->primary()->is_writable());
        $this->assertTrue($plan->is_empty());
        $this->assertNotEmpty($plan->primary()->messages);
    }

    public function test_the_bake_config_names_each_folder_and_puts_parents_first(): void {
        // The contract with oer-sandbox: PLUGIN_DIR_ beside PLUGIN_ZIP_, and a
        // parent installed before anything that lives inside its folder.
        $this->resetAfterTest();

        // Child first, so row order alone would put it first.
        $this->allowlist_row('oerxsub', 'rooms', 'mod/oerxparent/sub/rooms');
        $this->allowlist_row('mod', 'oerxparent', 'mod/oerxparent');

        $file = config::render(config::current());

        $this->assertStringContainsString("BAKE_PLUGINS_5.2=mod:oerxparent oerxsub:rooms\n", $file);
        $this->assertStringContainsString("PLUGIN_DIR_oerxsub_rooms_5.2=mod/oerxparent/sub/rooms\n", $file);
        $this->assertStringContainsString("PLUGIN_DIR_mod_oerxparent_5.2=mod/oerxparent\n", $file);
        // The lines older sandbox scripts read are still there.
        $this->assertMatchesRegularExpression('/^PLUGIN_ZIP_oerxsub_rooms_5\.2=\S+$/m', $file);
        $this->assertMatchesRegularExpression('/^PLUGIN_SHA256_oerxsub_rooms_5\.2=\S+$/m', $file);
    }

    /**
     * A walker over the fakes, planning for 5.0 and 5.2.
     *
     * @return dependency_walker
     */
    private function walker(): dependency_walker {
        return new dependency_walker(
            new source_resolver($this->fetcher),
            new zip_inspector(),
            $this->locator,
            ['5.0', '5.2'],
        );
    }

    /**
     * Publish mod_oerxparent, which declares oerxsub in "sub" and bundles oerxsub_builtin.
     */
    private function publish_parent(): void {
        $url = 'https://example.org/mod_oerxparent.zip';
        $this->locator->urls['mod_oerxparent'] = $url;
        $this->fetcher->zips[$url] = file_get_contents($this->builder->build_parent(
            'mod_oerxparent',
            ['oerxsub' => 'sub'],
            ['oerxsub_builtin' => 2026070100]
        ));
    }

    /**
     * Read a ZIP the way an admin's upload is read.
     *
     * @param string $zip
     * @return plugin_meta
     */
    private function inspect(string $zip): plugin_meta {
        return (new zip_inspector())->inspect($zip, make_request_directory(), 'https://example.org/root.zip');
    }

    /**
     * Put a baked, active 5.2 row on the allowlist.
     *
     * @param string $type
     * @param string $name
     * @param string $installdir
     */
    private function allowlist_row(string $type, string $name, string $installdir): void {
        global $DB;

        $DB->insert_record('local_oerexchange_pluginallowlist', (object) [
            'plugintype' => $type,
            'pluginname' => $name,
            'component' => $type . '_' . $name,
            'moodlebranch' => '5.2',
            'sourceurl' => 'https://example.org/' . $type . '_' . $name . '.zip',
            'sha256' => str_repeat('a', 64),
            'status' => 'active',
            'bake' => 1,
            'installdir' => $installdir,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * The entry planned for one component.
     *
     * @param ingest_plan $plan
     * @param string $component
     * @return entry_plan
     */
    private function entry(ingest_plan $plan, string $component): entry_plan {
        foreach ($plan->entries as $entry) {
            if ($entry->component === $component) {
                return $entry;
            }
        }
        $this->fail($component . ' is not in the plan');
    }

    /**
     * Component names of some entries.
     *
     * @param entry_plan[] $entries
     * @return string[]
     */
    private function components(array $entries): array {
        return array_map(static fn (entry_plan $e) => $e->component, $entries);
    }
}
