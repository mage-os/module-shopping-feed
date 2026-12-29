# Contributing

Changes should preserve the module's independent `MageOS_ShoppingFeed` identity and its ability to coexist with the original Rocket Web packages.

Before opening a pull request, run:

```bash
composer validate --strict --no-check-publish
php dev/tests/validate.php
php dev/tests/validate-wiki.php
php dev/tools/changelog.php check
node --test dev/tests/frontend/*.test.cjs dev/tests/ci/*.test.cjs
find . -path './.git' -prune -o -path './vendor' -prune -o -type f \( -name '*.php' -o -name '*.phtml' \) -print0 | xargs -0 -n1 php -l
```

Install the pinned development tools once, using the newest PHP the module supports, then run the coding standard and static analysis:

```bash
composer update
vendor/bin/phpcs
vendor/bin/phpstan analyse --memory-limit=-1
php dev/tests/check-phpstan-baseline.php --git-ref=origin/main phpstan-baseline.neon
```

PHPCS warnings fail the run. Keep any exception narrow: an inline `// phpcs:ignore Sniff.Code -- reason` on the line that needs it, never a file or directory exclusion without discussion. PHPStan runs at level 8 against `phpstan-baseline.neon`, the reviewed debt from earlier releases. New and changed code must not add baseline entries or raise their counts. When you fix baselined debt, PHPStan reports the pattern as unmatched; remove that entry by hand. Never regenerate the whole baseline.

When a Magento or Mage-OS checkout is available, also run:

```bash
php dev/tests/validate-magento-xml.php /path/to/magento
MAGENTO_ROOT=/path/to/magento php /path/to/magento/vendor/bin/phpunit -c phpunit.xml.dist
MAGENTO_ROOT=/path/to/magento node --test dev/tests/magento-ui-form.test.cjs
```

Make new user-visible text translatable: `__()` with `%1` placeholders in PHP, `$t()` from `mage/translate` in JavaScript, `i18n` bindings in Knockout templates, and `translate` attributes in XML. Add the phrases to `i18n/en_US.csv`. Storefront scripts go through `$secureRenderer->renderTag()` on Luma or `$hyvaCsp->registerInlineScript()` on Hyvä. Test the actual theme under its enforced Content Security Policy; registration alone does not prove full strict-CSP compatibility.

Do not add an implicit migration from legacy tables or configuration. A migration feature must preview its work, preserve the source data, and require explicit confirmation before activating schedules or uploads.

Admin editor changes must target the active UI Component forms and providers, not the retained legacy tab templates. Read [the implementation guide](docs/ui-component-editor.md), [release acceptance and dated evidence](docs/wiki/Release-Acceptance.md), and [release acceptance plan](ACCEPTANCE-TEST-PLAN.md). Passing tests for old templates do not establish new-form coverage. Verify saved values through reload and generation, including category IDs and all promotion dates.

Update the relevant wiki source, README, and acceptance record when behavior or release status changes, and add a changelog entry as described under [Pull request workflow](#pull-request-workflow). Follow [wiki maintenance](docs/WIKI-MAINTENANCE.md); the public wiki is published separately. Preserve historical results and link them to newer evidence rather than turning them into an unsupported current acceptance claim.

Report security problems privately as described in [SECURITY.md](SECURITY.md).

## Pull request workflow

A review here is tied to one commit. The reviewer reproduces the problem on `main`, tests the head of the pull request, and runs the suites again. A push after that asks for the same work a second time, and a conflict stops the review until it is resolved. These rules keep a pull request reviewable once and mergeable when it is approved.

### Decide the shape before you branch

List the files each change will touch.

- Changes that share no code and do not depend on each other get one pull request each, branched from the current `main`.
- Changes that touch the same code, or where one needs the other, go into one stack, in the order they have to merge. See [Stacks](#stacks).
- Never merge another feature branch into yours. GitHub then shows both changes in one diff, and the reviewer cannot see which pull request has to merge first.

Keep one issue to a pull request, and keep at most three waiting for review at a time. A stack counts as one. Work that a review turns up and the fix does not need goes to a new issue.

### Changelog and acceptance plan

Do not edit `CHANGELOG.md`. When every pull request appends to the same list there, each merge puts all the others in conflict. Add a file to `changelog.d/` instead, as [its README](changelog.d/README.md) describes. The release pull request merges those files into the changelog.

In `ACCEPTANCE-TEST-PLAN.md`, put a new check beside the check it extends, or change that check, inside the section for the feature. Do not add it at the end of the section, where other pull requests add theirs.

### While it is under review

- Update the branch only when GitHub reports a conflict, or once right before the merge. Do not merge `main` into it to stay current: a push after an approval sends the pull request back to review.
- When you resolve a conflict, say in a comment which files conflicted and what you kept.
- Answer each finding in its thread with the commit that fixes it, and push the fixes for one review together.
- Checks that also fail on `main` are not fixed in your pull request. Fix `main` in a pull request of its own and merge that first. A pull request with failing checks is not merged, dependency updates included.

### Stacks

A stack is a chain of pull requests in which each one targets the branch below it and shows only its own diff. Use GitHub's stacked pull requests for it. The [quickstart](https://docs.github.com/en/pull-requests/get-started/stacked-prs-quickstart) covers the `gh stack` commands.

- Order the stack so that each layer works and passes the checks with only the layers below it.
- A stack merges from the bottom up, so put the change that is most likely to be approved first.
- To change a lower layer, commit there and let `gh stack` rebase the layers above it. Do not merge the branches into each other by hand.
- Every branch of a stack lives in this repository. From a fork, open the first pull request only, and the next one after it merges.
