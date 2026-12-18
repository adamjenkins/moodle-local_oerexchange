# Release notes — 1.2.7

- **Third-party filters in the sandbox**: "Sandbox: text filters" on the sandbox configuration page
  now also lists every filter plugin baked into the bundle from the plugin allowlist (for example
  ChemJax), after Moodle's own filters, with the same choice: leave at Moodle's default, On or Off.
  "Apply these filters to headings and names too" covers them as well. A filter taken off the
  allowlist, or no longer baked, is no longer offered or sent to the build.
- **Bundles to build**: the help now explains oer-sandbox's version rules. A version on its own
  ("5.3") builds that version's newest release, ":tip" builds the branch head and ":v5.3.1" pins a
  release. The default is now "5.3 5.2 5.0"; names such as MOODLE_503_STABLE still work.
- **Moodle Marketplace**: the plugin allowlist calls the moodle.org plugin store by its current
  name, "Moodle Marketplace", instead of "Moodle plugins directory", in English and Japanese.

No database changes.
