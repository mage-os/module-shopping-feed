# Contributing

Changes should preserve the module's independent `MageOS_ShoppingFeed` identity and its ability to coexist with the original Rocket Web packages.

Before opening a pull request, run:

```bash
composer validate --strict --no-check-publish
php dev/tests/validate.php
php dev/tests/validate-wiki.php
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

Update the relevant wiki source, README, and acceptance record when behavior or release status changes, and leave the changelog to the pull request title, as described under [Pull request workflow](#pull-request-workflow). Follow [wiki maintenance](docs/WIKI-MAINTENANCE.md); the public wiki is published separately. Preserve historical results and link them to newer evidence rather than turning them into an unsupported current acceptance claim.

Report security problems privately as described in [SECURITY.md](SECURITY.md).

## Pull request workflow

A review here is tied to one commit. The reviewer reproduces the problem on `main`, tests the head of the pull request, and runs the suites again. A push after that asks for the same work a second time, and a conflict stops the review until it is resolved. These rules keep a pull request reviewable once and mergeable when it is approved.

### Decide the shape before you branch

List the files each change will touch.

- Changes that share no code and do not depend on each other get one pull request each, branched from the current `main`. They can all be open at once.
- Changes that touch the same code, or where one needs the other, go into one stack. See [Stacks](#stacks).
- Never merge another feature branch into yours. GitHub then shows both changes in one diff, and the reviewer cannot see which pull request has to merge first.
- A new setting, table, Admin section or command starts with a short proposal in an issue: what it adds, the schema, and what changes for an existing store. Wait for a maintainer to agree before you write it.

Keep one issue to a pull request. There is no limit on lines, but a pull request that touches more than about 15 files usually holds more than one change, and a reviewer can ask you to split it. Some changes are wide by nature, such as a dependency upgrade or a new Admin grid and form. Say so in the description. Work that a review turns up and the fix does not need goes to a new issue.

### Title and changelog

Do not edit `CHANGELOG.md`. When every pull request appends to the same list there, each merge puts all the others in conflict. [Release Please](https://github.com/googleapis/release-please) writes the changelog and picks the version from the commits on `main`, and the pull request title becomes that commit. Write the title as a [Conventional Commits](https://www.conventionalcommits.org/en/v1.0.0/) message, for the merchant who will read it in the changelog:

| Title | Next release | In the changelog |
| --- | --- | --- |
| `fix: keep products without a category` | Patch | Yes |
| `feat: add a Snapchat preset` | Minor | Yes |
| `feat!: remove the legacy editor templates` | Major | Yes, as a breaking change |
| `docs:`, `test:`, `ci:`, `refactor:`, `build:`, `style:` or `chore:` | None | No |

CI checks the form of the title. The types it accepts are listed in `release-please-config.json`.

If an existing store will see different output or has to act after the upgrade, explain it under "Upgrade impact" in the description. The title alone cannot carry that.

In `ACCEPTANCE-TEST-PLAN.md`, put a new check beside the check it extends, or change that check, inside the section for the feature. Do not add it at the end of the section, where other pull requests add theirs.

### While it is under review

- If an AI model wrote the code, end the description with its name and reasoning level: `Written with claude-opus-5-6, high reasoning.` End a review or a comment written with AI the same way, and review with a different model from the one that wrote the code.
- Do not make an AI the author or co-author of a commit. Turn off the `Co-Authored-By` line your tool adds, because GitHub lists it as a contributor and a squash merge carries it to `main`.
- Update the branch only when GitHub reports a conflict, or once right before the merge. Do not merge `main` into it to stay current: a push after an approval sends the pull request back to review.
- When you resolve a conflict, say in a comment which files conflicted and what you kept.
- Answer each finding in its thread with the commit that fixes it, and push the fixes for one review together.
- Checks that also fail on `main` are not fixed in your pull request. Fix `main` in a pull request of its own and merge that first. A pull request with failing checks is not merged, dependency updates included. The exception is a change to CI that cannot pass without the fix: put the two in one pull request and say why.

Maintainers merge with squash and keep the pull request title as the commit message. A merge commit or a rebase would put the review commits on `main`, where Release Please reads them instead of the title.

### Stacks

A stack is a chain of pull requests in which each one targets the branch below it and shows only its own diff. Use GitHub's stacked pull requests for it. The [quickstart](https://docs.github.com/en/pull-requests/get-started/stacked-prs-quickstart) covers the `gh stack` commands.

- A stack merges from the bottom up. Put the most urgent change at the bottom, and anything another change depends on below the change that needs it.
- Each layer works and passes the checks with only the layers below it, and each one needs its own approval.
- To change a lower layer, commit there and let `gh stack` rebase the layers above it. Do not merge the branches into each other by hand.
- Every branch of a stack lives in this repository. From a fork, open the first pull request only, and the next one after it merges.

## Releases

Release Please keeps one draft pull request open, titled `chore: release` and the next version. It updates the changelog in it each time a feature or fix lands on `main`. A release takes whatever is finished, and no release waits for a feature that is not ready.

1. Write `docs/releases/<version>.md` with the upgrade notes in a `docs:` pull request and merge it. Collect them from "Upgrade impact" in the merged pull requests.
2. Check that `main` is green and read the changelog in the release pull request.
3. Mark the release pull request ready, get it approved and merge it with squash. That creates the tag and the GitHub release.
4. Confirm that the tag and Packagist point at the same commit.

To correct an entry, edit the description of the merged pull request it came from, as [Release Please describes](https://github.com/googleapis/release-please#how-can-i-fix-release-notes), and not the release pull request. Release Please overwrites that one on the next merge.
