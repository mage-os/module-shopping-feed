# Unreleased changelog entries

Each pull request adds one file here instead of editing `CHANGELOG.md`. Two pull requests that append to the same list in `CHANGELOG.md` conflict as soon as one of them merges. Two that add different files do not.

## Add an entry

Name the file after the issue or pull request and a few words, in lowercase with hyphens: `60-commerce-parent-lookup.md`. Write the text exactly as it should appear in the changelog, under the heading of its category:

```markdown
### Fixed

- Find the right parent for **Complex Product Context Prioritization** on Adobe Commerce. The lookup compared the parent's entity ID with link tables that hold its row ID (#60).
```

A file can hold several entries and several categories. The categories, in the order a release lists them, are Added, Changed, Deprecated, Removed, Fixed, Security, Compatibility, CI, Documentation and Known issues.

Say what changes for a merchant, name the setting or column as the Admin shows it, and put anything that changes feed output after an upgrade in bold. Link the issue or pull request at the end of the entry.

Check the file before you push:

```bash
php dev/tools/changelog.php check
```

## At release time

The release pull request merges every file into the `## Unreleased` section of `CHANGELOG.md` and deletes them. Entries already in that section stay first; the files follow in the order of their names.

```bash
php dev/tools/changelog.php preview
php dev/tools/changelog.php compile
```

`preview` prints the section without changing anything. After `compile`, rename the heading to the version and date as before.
