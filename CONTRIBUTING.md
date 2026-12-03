# Contributing to Plane

Thank you for showing an interest in contributing to Plane! All kinds of contributions are valuable to us. In this guide, we will cover how you can quickly onboard and make your first contribution.

## Submitting an issue

Before submitting a new issue, please search the [issues](https://github.com/dknijl/backtask/issues) tab. Maybe an issue or a [Forum](https://forum.plane.so) thread already exists and might inform you of workarounds. Otherwise, you can give new information.

While we want to fix all the [issues](https://github.com/dknijl/backtask/issues), before fixing a bug we need to be able to reproduce and confirm it. Please provide us with a minimal reproduction scenario using a repository or [Gist](https://gist.github.com/). Having a live, reproducible scenario gives us the information without asking questions back & forth with additional questions like:

- 3rd-party libraries being used and their versions
- a use-case that fails

Without said minimal reproduction, we won't be able to investigate all [issues](https://github.com/dknijl/backtask/issues), and the issue might not be resolved.

You can open a new issue with this [issue form](https://github.com/dknijl/backtask/issues/new).

### Naming conventions for issues

The issue forms pre-fill a title prefix. Keep it and follow it with a clear, concise description:

- For bugs: `[bug]: [short description]`
- For features and improvements: `[feature]: [short description]`

**Examples:**

- `[bug]: API token expiry time not saving correctly`
- `[feature]: Allow custom time selection for token expiration`

This helps us triage and manage issues more efficiently.

## Local development

Use PHP 8.4 or later with Composer, and Node.js 22.22 or later with npm. Install dependencies, build the Svelte clients, then start Laravel from the repository root.

```sh
composer install
npm ci
npm run build
php artisan serve
```

The [local installation guide](docs/rewrite-inventory/local.md) covers SQLite storage, team access and browser tests. Run `php vendor/bin/phpunit`, `npm run check:frontend` and `npm run test:frontend` before submitting changes.

For local MCP clients, launch Laravel Boost with `APP_ENV=local php artisan boost:mcp` and the Svelte server with `npx -y @sveltejs/mcp@0.1.31`. Both use standard input and output.

## Missing a Feature?

If a feature is missing, you can directly _request_ a new one [here](https://github.com/dknijl/backtask/issues/new?template=--feature-request.yaml). You also can do the same by choosing "Feature request" when raising a [New Issue](https://github.com/dknijl/backtask/issues/new/choose) on our GitHub Repository.
If you would like to _implement_ it, an issue with your proposal must be submitted first, to be sure that we can use it. Please consider the guidelines given below.

## Coding guidelines

To ensure consistency throughout the source code, please keep these rules in mind as you are working:

- All features or bug fixes must be tested by one or more specs (unit-tests).
- Run `npm run check` for Svelte and TypeScript diagnostics and frontend unit tests. [Frontend checks](docs/frontend-checks.md)
- Follow the [development guide](AGENTS.md) for Laravel migrations, database contracts and frontend conventions.

## Submitting a pull request

1. Branch from `main` and run the PHP and frontend checks for the affected paths.
2. Include a regression test for behavior changes and screenshots for UI changes.
3. Use the [copyright header](COPYRIGHT_CHECK.md) for new Python and TypeScript source.

## Ways to contribute

- Try Plane Cloud and the self hosting platform and give feedback
- Add new integrations
- Add or update translations
- Help with open [issues](https://github.com/dknijl/backtask/issues) or [create your own](https://github.com/dknijl/backtask/issues/new/choose)
- Share your thoughts and suggestions with us
- Help create tutorials and blog posts
- Request a feature by submitting a proposal
- Report a bug
- **Improve documentation** - fix incomplete or missing [docs](https://docs.plane.so/), bad wording, examples or explanations.

## Contributing to language support

Keep locale keys aligned with the English source dictionary. Preserve placeholders and markup when translating. Run `npm run check:i18n` before submitting locale changes.

## Need help? Questions and suggestions

Questions, suggestions, and thoughts are most welcome. We can also be reached in our [Forum](https://forum.plane.so).
