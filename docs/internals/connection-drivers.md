# Connection & drivers

## Execution path

`Connection` connects **lazily** — the constructor opens the PDO only when the `lazy`
option is falsy; otherwise the first `getPdo()`/`getDriver()`/`preprocess()` triggers
`connect()` (which also instantiates the driver from `PDO::ATTR_DRIVER_NAME`, builds
the `SqlPreprocessor`, and fires `onConnect`).

`Driver::initialize()` runs its queries through the connection, so `$pdo` has to be assigned
before it, though not until the driver exists. When it fails, `$pdo` is dropped again; the next
query would otherwise run on a connection without the required charset or sqlmode.

**The MySQL charset is set twice, in the DSN and by `SET NAMES`, and both are needed.** PDO
escapes strings for the charset of the DSN, so with a different one on the server a value can
leave its quotes (GBK, SJIS and others). `SET NAMES` keeps the default collation of the server
and works even when the server ignores the charset of the client.

`query()` = `preprocess()` (which runs the preprocessor only when there are
parameters) → `new ResultSet(...)`. **The SQL actually executes in the `ResultSet`
constructor, not in `query()`** — so timing, binding, and exception conversion all
live there (see results-and-types.md). The `fetch*` shortcuts on `Connection` just
delegate to `query(...)->fetch*()`.

## The `Driver` dialect abstraction

Each engine implements `Driver`: `delimite` (identifier quoting — MySQL backticks,
PgSql double-quotes, both doubling), `formatDateTime`/`formatDateInterval`/`formatLike`,
`applyLimit`, schema reflection (`getTables`/`getColumns`/`getIndexes`/`getForeignKeys`/
`getColumnTypes`), `convertException`, and `isSupported` over the `Support*` feature
constants.

`formatLike` returns a finished SQL literal. MySQL and PgSql escape the wildcards first and quote
the whole pattern last; a pattern changed after quoting can leave its quotes in a multibyte charset.

**`applyLimit` is the most dialect-divergent piece** — MySQL uses `LIMIT` (with the
`LIMIT 18446744073709551615 OFFSET` trick for offset-only), PgSql separate `LIMIT`/
`OFFSET`, SQL Server `OFFSET … ROWS FETCH NEXT … ROWS ONLY`, MS SQL/ODBC inject a
`TOP n` (no offset), Oracle wraps in a `ROWNUM` subquery. Result-set type detection is
per-driver `getColumnTypes`: PgSql and MsSql map the whole result set via
`Helpers::detectTypes`, MySQL/SQLite/Sqlsrv go column-by-column via
`Helpers::detectType`, and Odbc/Oci detect nothing. MySQL adds dialect rules
(`NEWDECIMAL` precision 0 → integer, `TINY` len 1 + `convertBoolean` → bool, `TIME` →
interval).

## Exception mapping

```
\PDOException → DriverException
                 ├── ConnectionException → ConnectionLostException
                 ├── ConstraintViolationException
                 │     ├── ForeignKey / NotNull / Unique / CheckConstraintViolation
                 ├── DeadlockException      (Retryable)
                 └── LockTimeoutException   (Retryable)
```

Note `Deadlock`/`LockTimeout` extend `DriverException` **directly**, not the
constraint hierarchy, and both implement the `RetryableException` marker (used by
`transaction()` retries). `ConnectionLostException` deliberately does not — a
connection lost during `COMMIT` has an unknown outcome, so an automatic retry could
apply the transaction twice. The mapping is **per driver** in
`convertException`: MySQL keys on the numeric error code, PgSql on the SQLSTATE; an
unrecognized error falls back to a bare `DriverException::from()`. `DriverException::from`
parses `errorInfo`, or the `SQLSTATE[..] [..] ..` pattern from the message when
`errorInfo` is absent. Conversion is invoked in `ResultSet` (when the query is executed and when
its rows are read, attaching the query string and params) and in `getInsertId()` and `quote()`;
`connect()` uses `ConnectionException::from` directly because the driver does not exist yet.
