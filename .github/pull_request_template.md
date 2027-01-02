<!--
Title: "fix: what changed" or "feat: what changed". It becomes the changelog entry.
CONTRIBUTING.md, "Pull request workflow", explains the rules behind this form.
-->

## What this changes

<!-- What was wrong or missing, and what the module does now. Link the issue: Fixes #123 -->

## How to reproduce and verify

<!-- The steps that show the problem on `main`, then what the same steps give on this branch. -->

- Reproduced on `main` at commit:
- New tests that fail on that commit:

## Upgrade impact

<!-- Feed output, settings, schema or commands that change for an existing store. Write "None" if nothing does. -->

## Not tested

<!-- Editions, platform versions, themes or data sizes you could not cover. Write "Nothing left out" if that is the case. -->

## Checklist

- [ ] One issue, one pull request. Work the review turns up that this fix does not need goes to a new issue.
- [ ] `CHANGELOG.md` is not edited. The title says what the changelog should say.
- [ ] The checks in CONTRIBUTING.md pass locally.
- [ ] This does not depend on another open pull request, or it is part of a stack and says where.

<!-- If an AI model wrote the code, end with its name and reasoning level. Delete this line if none did. -->
Written with MODEL, LEVEL reasoning.
