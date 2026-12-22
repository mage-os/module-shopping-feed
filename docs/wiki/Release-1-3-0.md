# Release 1.3.0

> Documentation baseline: 1.3.0. Last reviewed: 2026-12-22.

Version 1.3.0 combines [XML output](XML-Output), [Conditional Value](Conditional-Values), [Product Selection](Product-Selection), and [per-column modifiers](Columns-and-Directives#per-column-modifiers-130). Existing feeds retain their default delimited format; the new transformations and selection rules are opt-in.

Full [release notes](https://github.com/mage-os/module-shopping-feed/blob/main/docs/releases/1.3.0.md) describe the feature set, corrections, upgrade and rollback requirements. Follow the [1.3.0 upgrade checklist](Installation-and-Upgrade#upgrading-to-130) before enabling schedules or uploads.

Version 1.3.0 also documents parent-value inheritance, fixes conditional editor initialization, preserves XML shipping/image boundaries and invalid-row diagnostics, and supports keyboard modifier ordering. XML modifier processing uses UTF-8 and preserves repeated/nested values.

The [CI and documentation follow-up](https://github.com/mage-os/module-shopping-feed/pull/51) covers the dependency audits and upgrade guidance. The [release PR](https://github.com/mage-os/module-shopping-feed/pull/28) records validation and remaining acceptance work. Follow [Development and CI](Development-and-CI) and [Release acceptance](Release-Acceptance) to repeat checks.
