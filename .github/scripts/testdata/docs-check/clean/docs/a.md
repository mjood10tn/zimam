# First page

## Second section

## Second section

Same page: [top](#first-page), [the repeat](#second-section-1), [punctuation](#whats-new-in-v08).
Cross page: [b](b.md#details-with-code).

Addresses that are fine: 127.0.0.1, 0.0.0.0, 203.0.113.7, 198.51.100.1, 192.0.2.9, ::1, 2001:db8::1.
Networks on the allowlist: 192.168.0.0/16 and 10.0.0.0/8.
Not addresses: version 1.27.3, PHP 8.4, the time 12:30:45, `Cache::forget`, `[dead](nope.md)`.

```bash
# A link in a code block is not a link: [x](missing.md)
echo 10.20.30.40.50
```

## What's new in v0.8?

## The _big_ one

## foo-1

## foo

## foo

Links: [emphasis](#the-big-one), [taken](#foo), [taken twice](#foo-2), [angle](<b.md>), <a href="b.md#details-with-code">html</a>,
[ref][r] and a footnote[^1].

[r]: b.md
[^1]: A footnote is not a link.

Sslip hosts: panel.203-0-113-7.sslip.io and app.192.0.2.9.nip.io.
Prose: IPv6 form 2001:db8::1 and Cache::forget.
Not leaks: the key pair is generated with openssl, and https://example.ai/ is a host.
