# CLAUDE.md (SMS 2 / CRAD)

Read `docs/STATUS.md` first: architecture, environment variable names, deploy steps, branch workflow and the open task list for this repo and the Student Portal (`khnny/sms2-student-portal`).

- This repo is the **API provider** (`api/v1`) for the Student Portal and the other modules. Contract: `docs/INTEGRATION-API.md`.
- Never push to `main`. Branch from `develop` (`crad/`, `portal/`, `integration/`, `backup/`, `tools/`, `docs/`) and open a PR to `develop`. See `docs/BRANCHING.md`.
- Never commit secrets or `config/local.php`. Docs use placeholders only.
- Before a PR: `php tests/integration_api_test.php` and `php tools/lint-php.php`.
