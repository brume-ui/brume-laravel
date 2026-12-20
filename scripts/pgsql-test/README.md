# Local PostgreSQL regression suite

Run from this directory with local Composer dependencies, PHP PDO PostgreSQL, Node.js, Compose and a cached postgres:16 image. No npm dependencies are needed. The tests reset tables in the disposable database. Keep port 55468 free and use this fixture only.

1. Run `docker compose up --abort-on-container-exit --pull never` in one terminal. Wait for PostgreSQL to be ready.
2. Run `npm test` in another terminal. It verifies the database name, user and version, checks filters, migrations, promotions, action validation and menu fallback, then runs the full Pest suite. Logs, event streams and JUnit XML go to `build/pgsql-test` under the Laravel project.
3. Stop Compose and run `docker compose down`. PostgreSQL data lives on tmpfs. The timer stops the services after 30 minutes if left unattended.

The runner clears inherited database URLs and uses a fixed loopback connection. The Go parity fixture writers and a SQLite-specific filter case are skipped on PostgreSQL. Inspect the XML for other skips before accepting a run.

For a driver-by-driver comparison, run the following from the project root after PostgreSQL finishes. Use a separate checkout for simultaneous runs because storage fixtures use shared directories.

```sh
BRUME_TEST_DB=sqlite DB_DATABASE=:memory: vendor/bin/pest --compact --log-junit build/pgsql-test/sqlite.xml
php scripts/pgsql-test/coverage.php build/pgsql-test/sqlite.xml build/pgsql-test/full.xml
```

Check the printed SQLite-only list. The comparison rejects failing cases, different case sets, incomplete reports and cases skipped on both drivers.
