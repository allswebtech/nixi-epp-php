# Contributing

Thank you for helping. Bug reports, questions, documentation fixes and new features are all welcome,
and you do not need to be an EPP expert to start. There is no contributor agreement and no DCO sign-off:
open a pull request and that is enough.

## Ground rules

- Be kind; see the [Code of Conduct](CODE_OF_CONDUCT.md).
- **Never post secrets.** Remove passwords, auth codes, certificates, private keys and customer data from
  logs before you paste them. The library's logger already masks passwords and auth codes; check the rest.
- **Security problems go to a private report**, not an issue: see [SECURITY.md](SECURITY.md).
- **Tests never talk to a real registry.** Everything runs against the fake registry on 127.0.0.1.
  The one exception is the OT&E live suite (`php tests/ote/run.php`, see the README): it is opt-in,
  never runs in CI, refuses production, and only someone with their own OT&E accounts runs it. When you
  change how a command talks to the registry and have such accounts, its `report.json` is welcome in
  the pull request (it holds no passwords or auth codes).

## Set up

You need PHP 8.1 or newer with `openssl`, `dom` and `libxml`.

```bash
git clone https://github.com/allswebtech/nixi-epp-php.git
cd nixi-epp-php
php tests/run.php            # the whole suite, no Composer needed
php tests/run.php masking    # only the tests whose name contains "masking"
```

For static analysis, install the dev dependency once:

```bash
composer install
vendor/bin/phpstan analyse   # level max, must stay at "No errors"
```

`php tests/bench.php` measures the load time and 1,000 commands in one session.

## How the tests work

- `tests/run.php` is a small runner with no dependencies: `test('name', fn () => ...)` registers a test,
  and `eq()`, `ok()`, `contains()` and `throwsKind()` (in `tests/Support/assert.php`) check results.
  Any PHP warning, notice or deprecation fails the test.
- `tests/Support/fake-registry-server.php` is the fake .IN registry: real TLS that requires a client
  certificate from the test CA, real RFC 5734 framing, and state for domains, contacts, hosts and the
  message queue. A test can steer the next command into a fault with `$registry->steer([...])`
  (a wrong clTRID, a slow or oversized frame, a session-ending result, an echoed secret; the list is at
  the top of that file) and read every frame it received with `$registry->log()`.
- `tests/Support/Certs.php` makes every certificate at run time in a private temporary folder.
- `tests/xsd/` holds the IETF schemas; `tests/cases/06_xml.php` validates every command the library sends.

## Style

- PSR-12, `declare(strict_types=1)` in every file, PHP 8.1 syntax (no readonly classes, no typed class
  constants).
- No runtime dependencies. A new requirement needs a very good reason.
- Every value that goes into XML passes through `Xml::esc()` (or `Xml::el()`), and every input is checked
  in `Internal/Validate.php` before anything is sent, with an error that names the field.
- Messages are plain English sentences that say what to do.
- Every new behaviour gets a test, and every safety rule gets a test that fails without it.

## Adding a command

1. Read the RFC (and the registry's guide, if it says something different) for the command's XML.
2. Add the method to the right class in `src/Command/`: validate the input with `Validate`, build the XML
   with `Xml::el()`, send it with `$this->session->run('object:verb', $inner, $extension, $secrets)`,
   passing any auth code in `$secrets` so it is masked.
3. Return a small readonly result class in `src/Result/` that extends `Result`. Give ISO 8601 dates and a
   `date` object with their UTC days, like the other results. Keep the names the same as the Node.js
   library ([nixi-epp](https://github.com/allswebtech/nixi-epp-node)) so code can move between them.
4. Teach the fake registry (`tests/Support/FakeRegistry.php`) to answer it, and add tests in
   `tests/cases/`, including the command in the schema test in `06_xml.php`.
5. Document it in the README's Usage section and add a line to `CHANGELOG.md` under "Unreleased".

## Pull requests

- One topic per pull request, with a short description of why.
- `php tests/run.php` and `vendor/bin/phpstan analyse` pass; CI runs both on every supported PHP version.
- Write commit messages that say what changed and why, in plain sentences.
