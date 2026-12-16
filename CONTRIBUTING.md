# Contributing to Zimam

Thanks for helping. This page covers how to build, test and send a change.

## Build and test

Agent work happens on Linux. On Windows, use WSL with Ubuntu 26.04 and Go 1.27.

```bash
cd agent && test -z "$(gofmt -l .)" && go vet ./... && go test ./...
```

If you change a command in `agent/contract`, refresh the schemas and the command reference, and commit the result:

```bash
cd agent && go generate ./contract && go run ./tools/docgen
```

If you change a template, rewrite the golden files and review the diff:

```bash
cd agent && go test ./internal/templates -update
```

Panel (PHP 8.3 or newer):

```bash
cd panel && composer install && cp .env.example .env && php artisan key:generate && php artisan migrate && npm ci && npm run build
php artisan test
vendor/bin/pint --test
```

The panel runs against a fake agent by default (`ZIMAM_AGENT=fake`), so you don't need a server.

Installer (needs `bats`, on Linux):

```bash
bats installer/tests
```

End-to-end runs install Zimam in an LXD container or on a real server. See [e2e/README.md](e2e/README.md).

## Commits and pull requests

- Use [Conventional Commits](https://www.conventionalcommits.org/) with a scope, for example `fix(panel): show the right backup size`.
- Keep a pull request to one change, and say what it does and why.
- A pull request needs the required checks green: `agent`, `contract`, `configcheck`, `panel`, `installer`, `e2e`, `deps` and `docs`.
- Add or update tests and docs with the change.

## Security issues

Don't open an issue for a vulnerability. Report it privately. See [SECURITY.md](SECURITY.md).

## License

By contributing, you agree that your contribution is licensed under the Apache License 2.0, the same as the project. See [LICENSE](LICENSE).
