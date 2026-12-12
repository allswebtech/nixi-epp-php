# EPP XML schemas

The tests validate every command the library builds against these schemas.

- `epp-1.0.xsd`, `eppcom-1.0.xsd` (RFC 5730), `domain-1.0.xsd` (RFC 5731), `host-1.0.xsd` (RFC 5732),
  `contact-1.0.xsd` (RFC 5733), `rgp-1.0.xsd` (RFC 3915) and `secDNS-1.1.xsd` (RFC 5910) are unmodified
  copies from the [IANA XML registry](https://www.iana.org/assignments/xml-registry/xml-registry.xhtml#schema).
- `fee-0.7.xsd` is the formal syntax of
  [draft-brown-epp-fees-04](https://datatracker.ietf.org/doc/html/draft-brown-epp-fees-04) (section 5.3),
  the version of the Registry Fee Extension the .IN Registry offers. Only the page breaks of the draft
  text were removed; its copyright notice is kept at the top of the file.
- `idn-1.0.xsd` is the formal syntax of
  [draft-ietf-eppext-idnmap-02](https://datatracker.ietf.org/doc/html/draft-ietf-eppext-idnmap-02) (section 3.3),
  the IDN table extension the .IN Registry offers, copied the same way with its license text.
- `all.xsd` is a test-only wrapper that loads them all.

Copyright (c) IETF Trust and the persons identified as authors of the code. They are redistributed under
the Simplified BSD License as described in the IETF Trust's Legal Provisions Relating to IETF Documents
(<https://trustee.ietf.org/license-info>).
