# ADR-018: Verified TLS to the server

**Status:** Accepted
**Date:** 2026-12-28
**Authors:** Walmir Silva

## Context

Specification §22 asks this package for ASVS 5.0 level 2. At that level a
connection to a database is encrypted and does not fall back to plain text
(V12.3.1), the client checks the server's certificate before it uses the
connection (V12.3.2), and it can be told to trust one internal authority only
(V12.3.4).

A DSN could ask for all that, and nothing happened: `DsnParser` put `sslmode`
and the like in `ConnectionParams::$options`, which no driver read. Measured
with 5.1.0 on PHP 8.4.27 (libpq 17.12, mysqlnd) against PostgreSQL 16 and
MariaDB 10.11, each with a certificate that names 127.0.0.1 and is signed by a
private authority:

| The configuration asks for | PostgreSQL | MariaDB |
|---|---|---|
| nothing | TLS, server not checked | plain text |
| `sslmode=require` in the DSN | TLS, server not checked; plain text when the server has no TLS | plain text |
| `sslmode=verify-full` with another authority, or for another host name | connected all the same | plain text |
| `ATTR_SSL_VERIFY_SERVER_CERT` alone, in `driverOptions` | no such attribute | plain text |
| `ATTR_SSL_CA`, in `driverOptions` | no such attribute | verified; another authority or host name refused |

So a caller could require a verified server on MySQL, knowing the attribute, and
not on PostgreSQL; and a configuration that asked for it went to plain text
without a word.

## Decision

1. **One option for both servers.** `ConnectionParams::$tlsCaFile`, or
   `tls_ca_file` in a DSN, names the file of the authority that signed the
   server's certificate. With it PostgreSQL gets `sslmode=verify-full`,
   `sslrootcert` and `gssencmode=disable`, and MySQL `ATTR_SSL_CA` and
   `ATTR_SSL_VERIFY_SERVER_CERT`, whatever the other options say: the session
   runs over TLS, with a server whose certificate that authority signed for the
   configured host, or it does not open. MySQL also gets an empty
   `ATTR_SSL_CAPATH`: without the attribute PHP trusts the authorities in
   `openssl.capath` of php.ini as well.
2. **A request is applied or refused, never dropped.** The options `ssl*`,
   `channel_binding` and `gssencmode` go to libpq as written; `ssl*` options
   without an `sslmode` that needs TLS mean `verify-full`, since libpq falls
   back to plain text without one. The rest is refused with
   `UnusableTlsOptionException` (6021, family `Configuration`), before the
   driver connects:
   - on MySQL every one of them, since PDO has no such parameter there;
   - the names of other clients, such as `ssl-mode`, `useSSL` and `requiressl`;
   - `sslpassword`: PHP keeps the connection string in its stack traces, and the
     passphrase of a client key would be in them;
   - any request for a Unix socket of PostgreSQL, where libpq has no TLS and
     ignores `sslmode`: `verify-full` opened a session in plain text. The host
     has to be a name, an address or a list of them, since a blank, a quote or
     `;` is syntax to libpq and could hide a socket.

   A raw `#` in the DSN of a server is refused too (6016): what follows it is
   not part of a URI, and a request for TLS there would be lost.
3. **A persistent session keeps its transport.** PDO finds one by the
   connection string, the account and the name of a pool. On MySQL none of them
   says how the session travels, and one in plain text was handed to a
   connection that named an authority. A session with TLS attributes now has a
   pool named after them.
4. **A weaker value changes nothing.** An option set to `disable`, `allow`,
   `prefer`, `false` or the like asks for no TLS: it is left out, and the driver
   keeps its default.
5. **No switch turns the verification off.** `driverOptions` still go to PDO as
   the caller writes them, but for that name.
6. **The default stays** the one of the PHP driver: plain text on MySQL, TLS if
   the server offers it on PostgreSQL, the server unchecked. The README says to
   set `tlsCaFile` for every server that is not on the same machine.

## Alternatives Considered

| Alternative | Why not |
|---|---|
| Require TLS unless the caller opts out | every caller whose server has no certificate would stop connecting; that is for 6.0.0 to decide |
| Refuse the options of libpq too | a caller who writes `sslmode=require` and reaches a server with TLS works today, and works as asked from now on |
| Pass `sslmode=disable` to libpq | a DSN that carries it would lose the encryption it has today |
| Document `driverOptions` | PDO has no TLS attribute for PostgreSQL |
| A value object with every TLS option | the authority's file covers the requirement; a client certificate goes through the options of each driver |

## Consequences

- A PostgreSQL DSN with `sslmode=require` no longer connects to a server
  without TLS, and one with `verify-full` no longer accepts any certificate.
  A MySQL DSN with `sslmode`, `ssl-mode` or `ssl_ca` is refused until it says
  `tls_ca_file`.
- A refused server is `ConnectionException` 6010, as any other failed connect;
  the driver's text stays on `getPrevious()`.
- The authority's file is read on each connect, so replacing it needs no
  restart. A public authority is covered by the bundle of the system, such as
  `/etc/ssl/certs/ca-certificates.crt`.
- libpq prefers Kerberos encryption (GSSAPI) to TLS where both sides have it,
  whatever the `sslmode`, so an authority and the `ssl*` options send
  `gssencmode=disable`, a parameter of libpq 12 and later. A DSN that asks for
  `gssencmode=require`, without an authority, gets that encryption.
- A session on a Unix socket stays on the machine and takes no TLS option:
  mysqlnd too fails to connect there with an authority (6010).
- The lowest TLS version is the library's: TLS 1.2 in libpq, and the setting of
  OpenSSL for mysqlnd.
- A PHP built with libmysqlclient instead of mysqlnd cannot verify a MySQL
  server, so `tlsCaFile` is refused there (6021).

`tests/Unit/TlsOptionsTest.php` has what each driver receives and refuses;
`tests/Integration/Server/TlsServerTest.php` repeats the table above against
real servers.

## References

- OWASP ASVS 5.0.0, V12.3.1, V12.3.2 and V12.3.4.
- KaririCode Specification 4.8.1, §8.4, §22 and §32.3.
- PostgreSQL, [SSL support in libpq](https://www.postgresql.org/docs/current/libpq-ssl.html).
- ADR-011 (DSN parser) of this package.
