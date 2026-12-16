# Release notes — 1.2.5

- **Screenshots**: up to ten screenshots per resource (PNG, JPEG, GIF or WebP, 5 MB each), added on
  the resource's Edit details page by anyone who may edit it. They show as a row of thumbnails on
  the resource page, each opening the full-size image, under the same visibility rules as the
  resource. Deleting the resource, privacy erasure and uninstalling remove them.
- **Try it in your browser**: the resource page's trial button is now its main call to action, a
  large button with a play icon straight after the description and thumbnail, full width on a
  phone. The "turned off" and "too large" notices take its place when a trial is not offered.
- **Sandbox plugin allowlist, sub-plugins**: a sub-plugin of another non-core plugin (for example
  a room pack for `mod_vrroom`) can be put on the allowlist. Its install folder is found from the
  parent's `db/subplugins.json`, plugins bundled inside a parent's package are recognised as
  provided by it, and the sandbox configuration carries a `PLUGIN_DIR_` line for each so the bake
  places them. Baking them needs `oer-sandbox` from 2026-12-16 or later.
- **Sandbox plugin allowlist, refresh**: each entry has a Refresh button, and checkboxes with
  "Refresh selected" refresh several at once, fetching the newest release from the entry's source
  (GitHub or the Moodle plugins directory). Each entry now records where it came from and which
  release it holds. The allowlist table's columns sort.
- The background rollover preview stores its plan as JSON instead of serialized PHP.
- The sandbox configuration's stamp no longer changes when nothing in it has.

Database changes: four new columns on the sandbox plugin allowlist (install folder, package
details, origin type and origin), filled in for existing entries on upgrade.
