# Releasing

Composer installs from Packagist, and Packagist reads the public GitHub repository: a release is a Git
tag. Nothing is uploaded by hand.

## Once: make the repository public and register it on Packagist

1. On GitHub, open **Settings → General → Danger Zone → Change visibility** and make
   `allswebtech/nixi-epp-php` public.
2. In **Settings → Security**, turn on **Private vulnerability reporting** (SECURITY.md points to it).
3. Sign in to <https://packagist.org> with the GitHub account that manages the `allsweb` vendor, choose
   **Submit**, and enter `https://github.com/allswebtech/nixi-epp-php`. Packagist reads `composer.json`
   and creates `allsweb/nixi-epp`.
4. Enable the GitHub hook so every tag reaches Packagist at once: on the package page, follow
   **Set up GitHub hook** (or on GitHub add a webhook: payload URL
   `https://packagist.org/api/github?username=<packagist-user>`, content type `application/json`,
   the secret is your Packagist API token, events: just the push event).

## Every release

1. Make sure `main` is green in GitHub Actions (CI on every PHP version, PHPStan, Composer checks).
2. Pick the version by [Semantic Versioning](https://semver.org): a fix is `1.0.1`, a new feature `1.1.0`,
   a breaking change `2.0.0`.
3. In `CHANGELOG.md`, rename `## [Unreleased]` to `## [1.0.0] - 2027-01-15` (the version and today's
   date), start a new empty `## [Unreleased]` above it, and update the links at the bottom:

   ```
   [Unreleased]: https://github.com/allswebtech/nixi-epp-php/compare/v1.0.0...HEAD
   [1.0.0]: https://github.com/allswebtech/nixi-epp-php/releases/tag/v1.0.0
   ```

4. Set `NixiEppClient::VERSION` in `src/NixiEppClient.php` to the same version.
5. Commit, tag and push:

   ```bash
   git commit -am "Release 1.0.0"
   git tag -a v1.0.0 -m "1.0.0"
   git push origin main v1.0.0
   ```

6. On GitHub, open **Releases → Draft a new release**, choose the tag, and paste that version's
   changelog section as the notes.
7. Check <https://packagist.org/packages/allsweb/nixi-epp>: the new version appears within a minute
   (with the hook). Try it in an empty folder: `composer require allsweb/nixi-epp:^1.0`.

The Composer dist (the zip Packagist serves) holds only `src/`, `resources/`, `composer.json`,
`README.md`, `CHANGELOG.md` and `LICENSE`; `.gitattributes` keeps the tests and repository files out.
To see it before tagging: `git archive --format=zip HEAD | wc -c` and
`git archive --format=tar HEAD | tar -t`.
