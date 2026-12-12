# Security policy

## Reporting a vulnerability

Please report security problems **privately**, never in a public issue, pull request or discussion.

Use GitHub's private vulnerability reporting: open the repository's **Security** tab and choose
**Report a vulnerability** (or go to
<https://github.com/allswebtech/nixi-epp-php/security/advisories/new>). If that is not possible, write
to hi@allsweb.com with "nixi-epp security" in the subject.

Include what you found, the version, and the steps to reproduce it. Remove EPP passwords, auth codes,
certificates, private keys and customer data from anything you send.

We answer within a few working days, keep you informed while we fix it, and credit you in the advisory
unless you prefer otherwise. Please give us a reasonable time to release a fix before you publish.

## Supported versions

The latest 1.x release gets security fixes.

## What the library protects, and what it does not

- It always verifies the registry's TLS certificate (TLS 1.2 or newer, host name, expiry) and has no
  option to turn that off.
- It masks passwords and auth codes in logs, error messages and `var_dump()` output.
- It refuses DOCTYPE and entity declarations in registry answers, and never loads anything from the
  network while parsing.
- It does not protect your key file, password or server: keep the key outside any web root with mode
  600, and the password in the environment or a secrets store.
