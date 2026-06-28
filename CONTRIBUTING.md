# Contributing

## Local setup

Clone the repository and install dependencies:

```bash
git clone https://github.com/codysseydev/argus.git
cd argus
composer install
```

### Test prerequisites

Tests require a running Redis, PostgreSQL 16+, and MySQL 8. The included
`docker-compose.yml` provides all three:

```bash
docker compose up -d
```

> **Why Redis is always required.** `ArgusServiceProvider` opens a Redis buffer
> connection at boot. This means Redis must be available even when you are only
> testing the PostgreSQL or MySQL storage backend, not just when running
> Redis-specific test cases.

The docker-compose services listen on internal Docker network hostnames
(`redis`, `postgres`, `mysql`) which match the defaults in `phpunit.xml.dist`.
No additional environment configuration is needed when running tests inside
the `php` service container or against the docker-compose network.

If you run tests directly on your host machine, override the host variables to
point at `127.0.0.1` and ensure the ports are bound (the compose file uses
`expose` not `ports`; add port mappings locally if needed):

```bash
DB_PG_HOST=127.0.0.1 DB_MYSQL_HOST=127.0.0.1 REDIS_HOST=127.0.0.1 vendor/bin/phpunit
```

## Running the test suite

```bash
composer test
```

This runs `phpunit` across the `Unit` and `Integration` test suites.

## Code style

The project uses [Laravel Pint](https://laravel.com/docs/pint) with the
`laravel` preset (see `pint.json`). Check your changes before pushing:

```bash
vendor/bin/pint --test
```

Apply fixes automatically:

```bash
vendor/bin/pint
```

## Opening a pull request

1. Fork the repository and create a feature branch from `main`.
2. Make your changes, add tests for any new behaviour, and ensure all tests pass.
3. Run `vendor/bin/pint` to ensure the code style is clean.
4. Open a pull request against `main`. Describe what the change does and why.
5. A maintainer will review and merge once CI is green.
