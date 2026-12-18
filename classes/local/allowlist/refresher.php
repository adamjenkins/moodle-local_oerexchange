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
 * Checks an allowlisted plugin for a newer version and takes it.
 *
 * An entry pins the package that was newest when it was added. Refreshing
 * goes back to where it came from (origin), through the same resolve,
 * inspect and walk pipeline as adding it, and writes the result: new ZIP,
 * sha256, version, release and branches, plus any new dependencies. The bake
 * flag of an existing row is left as it is; a row the refresh creates
 * follows the plugin's own flag.
 *
 * Nothing is ever deleted. A branch the new release no longer supports keeps
 * its row, still on the old release, and the result says so.
 *
 * @package    local_oerexchange
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class refresher {
    /** The table the entries live in. */
    private const TABLE = 'local_oerexchange_pluginallowlist';

    /**
     * Constructor.
     *
     * @param source_resolver $resolver downloads packages
     * @param zip_inspector $inspector reads them
     * @param component_locator $locator finds a component in the Moodle Marketplace
     * @param string[]|null $deployed branches to plan for; defaults to the
     *                                deployed sandbox set
     */
    public function __construct(
        /** @var source_resolver */
        private readonly source_resolver $resolver,
        /** @var zip_inspector */
        private readonly zip_inspector $inspector,
        /** @var component_locator */
        private readonly component_locator $locator,
        /** @var string[]|null branches to plan for */
        private readonly ?array $deployed = null,
    ) {
    }

    /**
     * Refresh one plugin.
     *
     * Never throws for anything about the plugin itself: one failure must not
     * stop a bulk refresh, so every problem becomes a FAILED result.
     *
     * @param string $component frankenstyle name of an allowlisted plugin
     * @param string $workdir a writable directory for the download
     * @param bool $cansandbox whether the caller holds local/oerexchange:managesandbox;
     *                         without it, rows the refresh creates stay unbaked
     * @return refresh_result
     */
    public function refresh(string $component, string $workdir, bool $cansandbox): refresh_result {
        global $DB;

        $rows = $DB->get_records(self::TABLE, ['component' => $component], 'id');
        if (!$rows) {
            return $this->failed($component, get_string('allowlistrefreshgone', 'local_oerexchange'));
        }

        [$origintype, $origin] = $this->origin_of($rows);
        if (!origin::is_refreshable($origintype, $origin)) {
            return new refresh_result(
                $component,
                refresh_result::NOT_REFRESHABLE,
                get_string('allowlistrefreshnotrefreshable', 'local_oerexchange', $component)
            );
        }

        try {
            $meta = $this->fetch($component, $origintype, $origin, $workdir);
        } catch (resolution_exception $e) {
            return $this->failed($component, $e->getMessage());
        }

        if ($meta->component !== $component) {
            return $this->failed($component, get_string('allowlistrefreshothercomponent', 'local_oerexchange', $meta->component));
        }

        $before = $this->newest_row($rows);
        $fingerprint = self::fingerprint($meta->zipfilepath);
        if ($this->all_rows_hold($rows, $fingerprint)) {
            return new refresh_result(
                $component,
                refresh_result::UNCHANGED,
                get_string('allowlistrefreshunchanged', 'local_oerexchange', (object) [
                    'plugin' => $component,
                    'release' => self::label($before->pluginrelease, $before->pluginversion),
                ])
            );
        }

        // An entry the admin forced onto branches its version.php disowns
        // stays forced: refreshing must not quietly drop those branches.
        $forced = false;
        $baked = false;
        foreach ($rows as $row) {
            $forced = $forced || $row->notes === ingestor::NOTE_OVERRIDDEN;
            $baked = $baked || !empty($row->bake);
        }

        $ingestor = new ingestor();
        $provided = ingestor::allowlist_provided();
        unset($provided[$component]);
        $walker = new dependency_walker($this->resolver, $this->inspector, $this->locator, $this->deployed, $forced, $provided);
        $plan = $ingestor->preview($walker->walk($meta, $workdir, $origintype, $origin));

        $primary = $plan->primary();
        if ($primary === null || !$primary->is_writable()) {
            $reason = $primary !== null && $primary->action === entry_plan::NO_BRANCHES
                ? get_string('allowlistrefreshnobranches', 'local_oerexchange')
                : implode(' ', $primary?->messages ?? []);
            return $this->failed($component, $reason);
        }

        $ingestor->commit($plan, null, $cansandbox ? $baked : null);

        $oldbranches = array_values(array_unique(array_map(static fn ($r) => (string) $r->moodlebranch, $rows)));
        $newbranches = $primary->branches->branches;
        $details = [];
        if ($dropped = array_values(array_diff($oldbranches, $newbranches))) {
            $details[] = get_string('allowlistrefreshdropped', 'local_oerexchange', implode(', ', $dropped));
        }
        if ($added = array_values(array_diff($newbranches, $oldbranches))) {
            $details[] = get_string('allowlistrefreshaddedbranches', 'local_oerexchange', implode(', ', $added));
        }
        $newdeps = [];
        foreach ($plan->entries as $entry) {
            if ($entry->role === entry_plan::DEPENDENCY && $entry->action === entry_plan::ADD) {
                $newdeps[] = $entry->component;
            }
        }
        if ($newdeps) {
            $details[] = get_string('allowlistrefreshnewdeps', 'local_oerexchange', implode(', ', $newdeps));
        }
        if ($missing = array_map(static fn (entry_plan $e) => $e->component, $plan->unresolved())) {
            $details[] = get_string('allowlistrefreshunresolved', 'local_oerexchange', implode(', ', $missing));
        }

        return new refresh_result(
            $component,
            refresh_result::UPDATED,
            get_string('allowlistrefreshupdated', 'local_oerexchange', (object) [
                'plugin' => $component,
                'from' => self::label($before->pluginrelease, $before->pluginversion),
                'to' => self::label($meta->release, $meta->version),
            ]),
            $details
        );
    }

    /**
     * A package's contents, independent of how it was zipped.
     *
     * The stored ZIP is a repack, and repacking stamps the extraction time on
     * every entry, so the same plugin repacked twice has a different sha256.
     * Names, CRCs and sizes of the files do not change, and they are read
     * from the archive's directory without unpacking anything.
     *
     * @param string $zipfile
     * @return string
     */
    public static function fingerprint(string $zipfile): string {
        $zip = new \ZipArchive();
        if ($zip->open($zipfile, \ZipArchive::RDONLY) !== true) {
            return '';
        }

        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false || str_ends_with($stat['name'], '/')) {
                continue;
            }
            $entries[] = $stat['name'] . "\0" . $stat['crc'] . "\0" . $stat['size'];
        }
        $zip->close();
        sort($entries, SORT_STRING);

        return hash('sha256', implode("\n", $entries));
    }

    /**
     * Where the entry came from: the first row that knows.
     *
     * @param \stdClass[] $rows
     * @return array{0: string, 1: string}
     */
    private function origin_of(array $rows): array {
        foreach ($rows as $row) {
            if ((string) ($row->origintype ?? '') !== '') {
                return [(string) $row->origintype, (string) $row->origin];
            }
        }

        return ['', ''];
    }

    /**
     * Download and read the package at an origin.
     *
     * @param string $component
     * @param string $origintype
     * @param string $origin
     * @param string $workdir
     * @return plugin_meta
     * @throws resolution_exception
     */
    private function fetch(string $component, string $origintype, string $origin, string $workdir): plugin_meta {
        $url = $origin;
        if ($origintype === origin::DIRECTORY) {
            $branches = $this->deployed ?? \local_oerexchange\local\sandbox\playground::DEPLOYED_BRANCHES;
            $newest = $branches ? branch_mapper::branch_number((string) end($branches)) : null;
            $url = $this->locator->locate($origin, $newest);
            if ($url === null) {
                throw new resolution_exception('allowlistnotindirectory', $origin);
            }
        }

        $resolved = $this->resolver->resolve($url, $workdir);

        return $this->inspector->inspect($resolved->zipfilepath, $workdir, $resolved->sourceurl);
    }

    /**
     * Whether every row already stores a package with these contents.
     *
     * @param \stdClass[] $rows
     * @param string $fingerprint
     * @return bool
     */
    private function all_rows_hold(array $rows, string $fingerprint): bool {
        if ($fingerprint === '') {
            return false;
        }

        $fs = get_file_storage();
        $context = \context_system::instance();
        $seen = [];
        foreach ($rows as $row) {
            $itemid = (int) ($row->itemid ?: $row->id);
            $files = $fs->get_area_files($context->id, 'local_oerexchange', 'allowlist', $itemid, 'id', false);
            $file = reset($files);
            if (!$file) {
                return false;
            }
            // Rows of one plugin usually share one stored file (the file API
            // keeps one copy per content hash), so each is read once.
            $hash = $file->get_contenthash();
            if (!isset($seen[$hash])) {
                $path = make_request_directory() . '/stored.zip';
                $file->copy_content_to($path);
                $seen[$hash] = self::fingerprint($path);
            }
            if ($seen[$hash] !== $fingerprint) {
                return false;
            }
        }

        return true;
    }

    /**
     * The row carrying the newest version, for "from" in the result.
     *
     * @param \stdClass[] $rows
     * @return \stdClass
     */
    private function newest_row(array $rows): \stdClass {
        $newest = reset($rows);
        foreach ($rows as $row) {
            if ((int) $row->pluginversion > (int) $newest->pluginversion) {
                $newest = $row;
            }
        }

        return $newest;
    }

    /**
     * "0.2.8 (2026120502)", or whichever half is known.
     *
     * @param string|null $release
     * @param int|string|null $version
     * @return string
     */
    private static function label($release, $version): string {
        $release = (string) $release;
        $version = (string) $version;
        if ($release !== '' && $version !== '') {
            return $release . ' (' . $version . ')';
        }

        return $release !== '' ? $release : ($version !== '' ? $version : '?');
    }

    /**
     * A failure result.
     *
     * @param string $component
     * @param string $reason
     * @return refresh_result
     */
    private function failed(string $component, string $reason): refresh_result {
        return new refresh_result(
            $component,
            refresh_result::FAILED,
            get_string('allowlistrefreshfailed', 'local_oerexchange', (object) [
                'plugin' => $component,
                'reason' => $reason,
            ])
        );
    }
}
