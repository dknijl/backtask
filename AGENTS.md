# Agent Development Guide

The application uses Laravel and Svelte. Run commands from the repository root.

## Development

- Install the locked dependencies with `composer install` and `npm ci`.
- Build the three browser entries with `npm run build` and start the local SQLite application with `php artisan serve`.
- Laravel routes live in `routes/`, application code in `app/`, and migrations in `database/`.
- The Web, Admin and Space clients live in `resources/js/`. Use typed TypeScript, the shared theme and translated labels. Japanese is the default language.
- Preserve SQLite and PostgreSQL compatibility. Keep persisted installation checkpoints in sync with new migrations.

## Verification

- Run `php vendor/bin/phpunit` for the Laravel contracts. Set `PLANE_TEST_PG_SOCKET` to target a disposable PostgreSQL server.
- Run `npm run check:frontend`, `npm run test:frontend` and `npm run test:frontend:sqlite` for the frontend and browser flows.
- Add regression coverage for changed behavior and check access as an authorized and an unauthorized user for permission-sensitive changes.
- Validate native packaging changes against the workflows in `.github/workflows/`.

## Conventions

Use PascalCase for components and types, camelCase for TypeScript values and the project's existing naming conventions for Laravel. New Python and TypeScript source files carry the header from `COPYRIGHT.txt`. For changes to locale dictionaries, follow the repository's translate skill and run `npm run check:i18n`.
