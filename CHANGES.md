# Release notes — 1.2.4

Changes from the Moodle Plugins directory review.

- New capability `local/oerexchange:share` controls who can share and replace resources, on the
  share pages and in the `publish_resource` web service. Every signed-in user holds it by
  default, so nothing changes unless a site removes it from a role. The "Replace the file" button
  is hidden from anyone without it.
- Added the missing cache definition name (`cachedef_sandboxbundlestamp`).
- Global functions now carry the plugin prefix: `local_oerexchange_render_site_table()` and
  `local_oerexchange_print_plan()`.
- Temporary directories follow the site's directory permissions instead of 0777.
- Co-author and curator identifiers, allowlist branch names and rollover names use narrower
  input types.

New capability, so the version number moves. No database changes.
