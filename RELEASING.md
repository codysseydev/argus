# Release checklist

This checklist covers cutting a release of `codysseydev/argus`. For the
organisation-wide release policy (versioning guidelines, security advisory
process, etc.) see the `codysseydev/.github` repository.

## Steps

1. **Update CHANGELOG.md.** Move entries from `## [Unreleased]` into a new
   `## [X.Y.Z] - YYYY-MM-DD` section. Add the comparison URL at the bottom.

2. **Verify CI is green.** Ensure the `tests.yml` and `pint.yml` workflows
   pass on `main`. Fix any failures before tagging.

3. **Commit the CHANGELOG update.**

   ```bash
   git add CHANGELOG.md
   git commit -m "chore: prepare release vX.Y.Z"
   ```

4. **Tag the release.**

   ```bash
   git tag vX.Y.Z
   ```

5. **Push the commit and the tag.**

   ```bash
   git push origin main --tags
   ```

6. **Verify the GitHub Release.** The `release.yml` workflow triggers on the
   tag push, runs the full test suite, then creates a GitHub Release with
   auto-generated release notes. Confirm the release appeared at
   `https://github.com/codysseydev/argus/releases`.

7. **Verify Packagist picked up the tag.** Packagist updates itself via
   webhook on each push to `codysseydev/argus`. Check
   `https://packagist.org/packages/codysseydev/argus` and confirm the new
   version appears. If it does not appear within a few minutes, trigger a
   manual update from the Packagist package page.
