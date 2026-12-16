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
 * Writes a confirmed ingest plan to the allowlist.
 *
 * One row per plugin per branch, which is the shape every existing consumer
 * already reads (sandbox_launch.php's lookup, playground::is_baked_in(),
 * sandbox\config::render()'s BAKE_PLUGINS_<branch> grouping). Deriving the
 * branch set automatically changes how those rows come into existence, not
 * what they look like — so nothing downstream had to change.
 *
 * Writing is idempotent on (plugintype, pluginname, moodlebranch), which the
 * unique index added in 2026080300 now enforces: re-adding a plugin refreshes
 * its entry and replaces its mirrored ZIP rather than accumulating duplicates.
 *
 * @package    local_oerexchange
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class ingestor {
    /** The table every method here writes. */
    private const TABLE = 'local_oerexchange_pluginallowlist';

    /** The file area mirrored ZIPs live in — unchanged, allowlist_file.php serves from it. */
    private const FILEAREA = 'allowlist';

    /**
     * Marker written to notes when an entry exists only because an admin
     * overrode the plugin's declared Moodle versions.
     *
     * A fixed ASCII token rather than a sentence, so it stays comparable
     * whatever language the admin was working in. Without it, an entry
     * listing a plugin for a branch its own version.php disowns looks like a
     * bug to whoever finds it next.
     */
    public const NOTE_OVERRIDDEN = 'branches-overridden';

    /**
     * Re-label a plan against what is already on the allowlist.
     *
     * The walker cannot do this itself without a database, and keeping it
     * database-free is what makes it testable. So the ADD/REFRESH distinction
     * is settled here, immediately before the plan is shown for confirmation.
     *
     * @param ingest_plan $plan
     * @return ingest_plan
     */
    public function preview(ingest_plan $plan): ingest_plan {
        global $DB;

        // A dependency the walker could not find may already be on the
        // allowlist; the walker is told so by the page, but a plan built
        // without that knowledge (the CLI, a test) is settled here too.
        $provided = self::allowlist_provided();
        $dirs = $this->install_dirs($plan);

        $entries = [];
        foreach ($plan->entries as $entry) {
            if ($entry->action === entry_plan::UNRESOLVED && isset($provided[$entry->component])) {
                $entries[] = $entry->with_action(entry_plan::PROVIDED)->with_messages([
                    dependency_walker::provided_message($entry->component, $provided[$entry->component]),
                ]);
                continue;
            }

            if (!$entry->is_writable()) {
                $entries[] = $entry;
                continue;
            }

            $dir = $dirs[$entry->component] ?? null;
            if ($dir === null) {
                // Writing it would only move the failure to the bake, which
                // cannot place a plugin of an unknown type.
                $entries[] = $entry->with_action(entry_plan::NOPARENT)->with_messages(array_merge(
                    $entry->messages,
                    [get_string('allowlistnoparent', 'local_oerexchange', $entry->meta->plugintype)]
                ));
                continue;
            }
            $entry = $entry->with_installdir($dir);

            $exists = $DB->record_exists_select(
                self::TABLE,
                'plugintype = :plugintype AND pluginname = :pluginname',
                ['plugintype' => $entry->meta->plugintype, 'pluginname' => $entry->meta->pluginname]
            );

            $entries[] = $exists ? $entry->with_action(entry_plan::REFRESH) : $entry;
        }

        return $plan->with_entries($entries);
    }

    /**
     * Components the allowlist already provides.
     *
     * Every component on it, and every sub-plugin shipped inside the ZIP of
     * one that is (recorded in packageinfo when the entry was written).
     *
     * @return array<string, string> component => the allowlisted plugin providing it
     */
    public static function allowlist_provided(): array {
        global $DB;

        $provided = [];
        $rows = $DB->get_records(self::TABLE, null, 'id', 'id, component, plugintype, pluginname, packageinfo');
        foreach ($rows as $row) {
            $component = $row->component ?: $row->plugintype . '_' . $row->pluginname;
            $provided[$component] = $component;
            foreach (array_keys(self::package_info($row)['bundled']) as $bundled) {
                $provided[$bundled] ??= $component;
            }
        }

        return $provided;
    }

    /**
     * Where each plugin in a plan installs.
     *
     * Core's types first, then every sub-plugin type declared by a parent on
     * the allowlist or in the plan. Repeated until nothing new is learnt, so a
     * parent listed after its sub-plugin in the plan (the sub-plugin was the
     * one the admin pasted) still places it.
     *
     * @param ingest_plan $plan
     * @return array<string, string> component => folder relative to the web root
     */
    private function install_dirs(ingest_plan $plan): array {
        global $DB;

        $locator = install_locator::from_core();
        $rows = $DB->get_records_select(self::TABLE, 'installdir IS NOT NULL', null, 'id', 'id, installdir, packageinfo');
        foreach ($rows as $row) {
            $locator = $locator->with_parent((string) $row->installdir, self::package_info($row)['subplugintypes']);
        }

        $dirs = [];
        do {
            $learnt = false;
            foreach ($plan->entries as $entry) {
                if ($entry->meta === null || isset($dirs[$entry->component])) {
                    continue;
                }
                $dir = $locator->dir_for($entry->meta->plugintype, $entry->meta->pluginname);
                if ($dir === null) {
                    continue;
                }
                $dirs[$entry->component] = $dir;
                $locator = $locator->with_parent($dir, $entry->meta->subplugintypes);
                $learnt = true;
            }
        } while ($learnt);

        return $dirs;
    }

    /**
     * A row's packageinfo, decoded.
     *
     * @param \stdClass $row
     * @return array{subplugintypes: array<string, string>, bundled: array<string, int|null>}
     */
    public static function package_info(\stdClass $row): array {
        $info = json_decode((string) ($row->packageinfo ?? ''), true);
        $info = is_array($info) ? $info : [];

        return [
            'subplugintypes' => is_array($info['subplugintypes'] ?? null) ? $info['subplugintypes'] : [],
            'bundled' => is_array($info['bundled'] ?? null) ? $info['bundled'] : [],
        ];
    }

    /**
     * Write the plan.
     *
     * @param ingest_plan $plan
     * @param bool|null $bake whether these entries should be baked into the
     *                        sandbox bundle; null leaves the flag untouched,
     *                        which is what a caller without
     *                        local/oerexchange:managesandbox must pass — such
     *                        a user re-adding a plugin must not be able to
     *                        clear a bake flag they cannot even see
     * @param bool|null $newbake the bake flag for rows this commit CREATES
     *                           when $bake is null: a refresh leaves existing
     *                           flags alone, but a dependency it adds should
     *                           follow the plugin that needs it
     * @return ingest_result
     */
    public function commit(ingest_plan $plan, ?bool $bake = null, ?bool $newbake = null): ingest_result {
        global $DB;

        $context = \context_system::instance();
        $now = time();

        $added = 0;
        $refreshed = 0;
        $components = [];

        // Keyed component, then branch, then row id, so a dependency can point at
        // the row of the entry that pulled it in, on the same branch. The
        // plan is ordered parents-first, so a parent's ids are always
        // already here by the time its dependencies are written.
        $rowids = [];

        foreach ($plan->entries as $entry) {
            if (!$entry->is_writable()) {
                continue;
            }

            $meta = $entry->meta;
            $sha256 = hash_file('sha256', $meta->zipfilepath);
            $components[] = $meta->component;

            foreach ($entry->branches->branches as $branch) {
                $existing = $DB->get_record(self::TABLE, [
                    'plugintype' => $meta->plugintype,
                    'pluginname' => $meta->pluginname,
                    'moodlebranch' => $branch,
                ]);

                $record = (object) [
                    'plugintype' => $meta->plugintype,
                    'pluginname' => $meta->pluginname,
                    'component' => $meta->component,
                    'moodlebranch' => $branch,
                    'sourceurl' => $meta->sourceurl,
                    'sha256' => $sha256,
                    'status' => 'active',
                    'pluginversion' => $meta->version,
                    'pluginrelease' => $meta->release,
                    'parentid' => $entry->parent !== null ? ($rowids[$entry->parent][$branch] ?? null) : null,
                    'timemodified' => $now,
                    // Set on every write, including a refresh: an entry that
                    // stops being an override must stop being marked as one.
                    'notes' => in_array($branch, $entry->branches->declined, true) ? self::NOTE_OVERRIDDEN : '',
                    'installdir' => $entry->installdir,
                    'packageinfo' => $meta->subplugintypes === [] && $meta->bundled === [] ? null : json_encode([
                        'subplugintypes' => $meta->subplugintypes,
                        'bundled' => $meta->bundled,
                    ]),
                ];

                // Kept when the plan does not know: a plan built without an
                // origin must not erase the one a refresh needs.
                if ($entry->origintype !== '') {
                    $record->origintype = $entry->origintype;
                    $record->origin = $entry->origin;
                }

                // The bake flag cascades from the plugin the admin asked for
                // to everything it pulled in: a baked plugin whose dependency
                // is only installed at trial boot is a plugin that does not
                // work in the bundle it was baked into.
                if ($bake !== null) {
                    $record->bake = $bake ? 1 : 0;
                }

                if ($existing) {
                    $record->id = $existing->id;
                    $DB->update_record(self::TABLE, $record);
                    $id = (int) $existing->id;
                    $refreshed++;
                } else {
                    if ($bake === null && $newbake !== null) {
                        $record->bake = $newbake ? 1 : 0;
                    }
                    $record->timecreated = $now;
                    $record->itemid = null;
                    $id = (int) $DB->insert_record(self::TABLE, $record);
                    $added++;
                }

                $this->store_zip($context, $id, $meta);
                $DB->set_field(self::TABLE, 'itemid', $id, ['id' => $id]);

                $rowids[$entry->component][$branch] = $id;
            }
        }

        return new ingest_result($added, $refreshed, array_values(array_unique($components)));
    }

    /**
     * Remove an allowlist entry entirely, with its mirrored ZIP.
     *
     * Distinct from disabling it. A disabled entry stays on the list and can
     * be switched back on; this is for an entry that should not be there at
     * all — added by mistake, or superseded — and it reclaims the stored ZIP,
     * which is the only part with any real size to it.
     *
     * Anything added as a dependency of this entry is deliberately KEPT, with
     * its parent link cleared. A dependency can be shared, and quietly
     * deleting plugins the admin did not name would be a worse surprise than
     * leaving one behind; the confirmation screen says how many there are so
     * the decision is informed.
     *
     * @param int $id the entry's id
     * @return string|null the component removed, or null if it was already gone
     */
    public function delete(int $id): ?string {
        global $DB;

        $entry = $DB->get_record(self::TABLE, ['id' => $id]);
        if (!$entry) {
            return null;
        }

        // The itemid is the row's own id for anything this plugin wrote; fall back
        // to the id for a row whose itemid was never populated.
        $itemid = (int) ($entry->itemid ?: $entry->id);
        get_file_storage()->delete_area_files(
            \context_system::instance()->id,
            'local_oerexchange',
            self::FILEAREA,
            $itemid
        );

        // Do this before the delete: a dangling parentid would render as a
        // missing "added as a dependency of" note rather than as nothing.
        $DB->set_field(self::TABLE, 'parentid', null, ['parentid' => $entry->id]);
        $DB->delete_records(self::TABLE, ['id' => $entry->id]);

        return $entry->component ?: ($entry->plugintype . '_' . $entry->pluginname);
    }

    /**
     * How many entries were added as dependencies of this one.
     *
     * @param int $id
     * @return int
     */
    public function count_dependents(int $id): int {
        global $DB;

        return $DB->count_records(self::TABLE, ['parentid' => $id]);
    }

    /**
     * Mirror the plugin ZIP into the entry's file area.
     *
     * Replaces whatever was there: an entry being refreshed must not end up
     * serving the previous release's ZIP alongside the new one, since
     * allowlist_file.php simply serves the first file it finds.
     *
     * @param \context $context
     * @param int $itemid the allowlist row's id, which is also its itemid
     * @param plugin_meta $meta
     */
    private function store_zip(\context $context, int $itemid, plugin_meta $meta): void {
        $fs = get_file_storage();
        $fs->delete_area_files($context->id, 'local_oerexchange', self::FILEAREA, $itemid);

        $fs->create_file_from_pathname([
            'contextid' => $context->id,
            'component' => 'local_oerexchange',
            'filearea' => self::FILEAREA,
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => $meta->pluginname . '.zip',
        ], $meta->zipfilepath);
    }
}
