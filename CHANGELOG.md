# Changelog

All notable changes to `allsweb/nixi-epp` are written down here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.0.0] - 2026-12-12

The first release.

### Added

- `NixiEppClient`: one EPP session over TLS 1.2+ with your client certificate, for the .IN Registry
  production and OT&E environments, with the registry's TRS 2026 server roots bundled (valid to
  4 March 2031). `connect()`, `close()`, `withSession()`, `hello()`, `health()` and `changePassword()`.
- Offline credential checks before every connection, and `NixiEppClient::checkCredentials()`: expired or
  not-yet-valid certificates, a key that does not match, a chain before the leaf, a CSR given as the
  certificate, encrypted keys, CA files; warnings under 30 days left, for RSA keys under 4096 bits and
  for a certificate whose common name is not the client ID.
- Domain commands: check (five names per command, optional fee-0.7 prices), info (the first contact of each
  role in `contacts`, every one in `contactList`, the Unicode name `uname` and the IDN table), create (DNSSEC, fee, idn-1.0 table), renew with
  `curExpDate`, update, delete, restore and the restore report (rgp-1.0), transfer request, query,
  approve, reject and cancel.
- Domain helpers: `setNameservers()` (reads the current name servers with hosts="del" and sends only
  the real additions and removals, compared without case, trailing dot or IDN form), `setLock()`,
  `setContacts()` (the exact set per role), `getAuthCode()`, `resetAuthCode()`.
- Registry reasons are read from `<result><value><msg>` (the .IN Registry's form) and from
  `<extValue><reason>`. Names in results are the ones sent, never an echoed U-label (the registry
  echoes them garbled). A registry refusal of an internationalised name links to the README's IDN
  answer, which lists what OT&E accepted (`.भारत` with the table `hi`; not `.in`).
- Session safety: a strict `clTRID` check on every answer (an answer without ours is never given ours);
  2500–2502 end the session; a session the registry closed while idle is noticed before a command is
  written into it; `withSession()` cannot be nested; a command sent from inside a command is refused.
- `changePassword()` returns the login result, refuses the current password, and says when the outcome
  is unknown.
- Contact commands: check, info, create (generated id and auth code when not given), update, delete.
- Host commands: check, info, create, update, delete, and the helpers `ensure()` (a host made by a
  parallel worker of yours between check and create counts as existing) and `setAddresses()`.
- Poll: `request()` (with the transfer a message is about) and `ack()`.
- `NixiEppException` with `kind`, `retryable`, `eppCode`, `clTRID`, `svTRID` and `reasons`.
- Validation before sending: domain and host names under .in and .भारत (with IDN conversion through
  ext-intl), contact ids, phones, ASCII-only postal addresses, auth codes, calendar dates, periods, DS
  records, fees; name server addresses must be public unicast (no documentation, private, loopback,
  link-local, multicast or other special-use address), and a host inside .in needs glue.
- Masking of passwords and auth codes in logs, errors and debug output, in every XML-escaped form.
  Secrets are held in objects that show only `***` (print_r, var_dump, var_export), and exceptions
  carry no call arguments in their traces, also on PHP 8.1.
- Only the configured CA is trusted: an empty `capath` keeps php.ini's `openssl.capath` out.
- Answers with an unbound namespace prefix are refused. A U-label must keep the LDH hyphen rules.
- Key or certificate material without its PEM header is named as such, and never echoed.
- `allowDocumentationAddresses`: a test-only option (with a host override) for documentation glue.
- Certificates and keys as a path, a PEM string or a one-line base64-encoded PEM; a value that is none of
  these is refused by its name and length only.
- `NixiEppClient::generateAuthCode()` and `generateContactId()`, from a secure random source.
- A fake .IN registry over real mutual TLS that answers like the registry's OT&E, for the offline test
  suite, and `tests/bench.php`.
- The opt-in OT&E live suite, `php tests/ote/run.php`: scenarios S01–S16 against your own OT&E accounts,
  with `report.json` and a masked transcript; it refuses production.

[Unreleased]: https://github.com/allswebtech/nixi-epp-php/compare/v1.0.0...main
[1.0.0]: https://github.com/allswebtech/nixi-epp-php/releases/tag/v1.0.0
