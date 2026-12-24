---
paths:
  - 'tests/**'
---

# Tests

## Run tests with isolated temporary MySQL when tool loopback is unavailable
When the tool runner cannot reach host MySQL at 127.0.0.1:3306, do not modify the host database or network binding. Start an isolated temporary MySQL instance from the installed Laragon mysqld binary on a separate port (for example 3307) with a temp datadir, migrate it before running Pest so Unit tests have schema, run the PHPUnit/Pest config through an auto-prepend autoload workaround if needed, then stop the process and delete the temp datadir. Never touch the host payroll_test database.
