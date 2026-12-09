<!--
Patch record of a release. Pushing a tag vX.Y.Z on a commit of main runs
.github/workflows/release.yml, which runs the tests and publishes the release with
generated notes and this template, with vX.Y.Z replaced by the tag.

To create the release by hand instead:

  gh release create vX.Y.Z --generate-notes --notes-file .github/RELEASE_NOTES_TEMPLATE.md

Fill in the fields below by editing the release once it is published.
-->

## Patch record

- Release tag: vX.Y.Z
- Components updated: list them here. A grouped Dependabot pull request shows only its group name under "Dependency updates", so copy the packages from its description.
- CVEs and advisories addressed: none
