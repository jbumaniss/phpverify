# Releasing PHPVerify

Maintainer procedure for publishing a version. See [Versioning and compatibility](README.md#versioning-and-compatibility) for the rules that decide the version number.

## Version authority

The annotated Git tag `vX.Y.Z` is the only source of the version. Composer reads versions from tags, so `composer.json` and the source code contain no version field or constant. Do not add one.

A published tag or GitHub release is never moved, deleted, re-created or rewritten. A defective release is corrected by a new patch release.

## 1. Choose the version

Compare the changes since the last tag against the compatibility rules:

- Before 1.0: bug fixes only → patch; new functionality, deprecations or a necessary breaking change → minor.
- From 1.0: bug fixes only → patch; compatible functionality or deprecations → minor; breaking change or removal of deprecated functionality → major.

Changes to verification semantics, extension contracts, CLI arguments or exit codes are classified explicitly, even when no PHP signature changes. A fix that turns a previously verified result into unknown or disproved because the earlier result was unsound is announced under **Changed** or **Fixed** with its compatibility impact.

## 2. Prepare the release

On a branch from up-to-date `main`:

1. Move the entries under `## [Unreleased]` in `CHANGELOG.md` into a new `## [X.Y.Z] - YYYY-MM-DD` section, dated with the intended release date, and leave `## [Unreleased]` empty.
2. Add migration notes for every breaking change or deprecation.
3. Update the link references at the bottom of `CHANGELOG.md`.
4. Update the release status and supported functionality in `README.md` if they changed.

## 3. Verify

Run from the repository root (prefix with `docker compose run --rm phpverify` when using Docker):

```sh
composer validate --strict
composer test
find bin src tests examples -type f \( -name '*.php' -o -path 'bin/*' \) -print0 | xargs -0 -n1 php -l
php bin/phpverify verify examples/reservation.php
git diff --check main...HEAD
```

All checks must pass. The example command must exit with status 0.

## 4. Review and merge

Open a pull request against `main` with the changelog section as its description. Merge only after review.

## 5. Tag

Tag the merged commit on `main`, not the release branch:

```sh
git switch main
git pull --ff-only origin main
git log -1 --format='%H %s'
git tag -a vX.Y.Z -m "PHPVerify X.Y.Z"
git push origin vX.Y.Z
```

Confirm that `git ls-remote --tags origin vX.Y.Z` shows the tag and that no tag of that name existed before.

## 6. Publish the GitHub release

Create the release from the existing tag, using the changelog section as the notes:

```sh
gh release create vX.Y.Z --verify-tag --title "PHPVerify X.Y.Z" --notes-file <notes-file>
```

Releases before 1.0 are experimental: add `--prerelease` and state the current limitations in the notes.

## 7. After the release

- Check that Composer resolves the new version, for example with `composer show jbumaniss/phpverify --all` from a project that uses the package.
- The package is not registered on Packagist. Until it is, consumers install it through a VCS repository entry (see the README).
