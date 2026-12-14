# Contributing to Laravel Webhook Shield

Thank you for considering contributing to **Laravel Webhook Shield**! Whether you are fixing a bug, adding a built-in provider verifier, improving the Inertia.js dashboard, or updating documentation, your help is appreciated.

## Requirements

Before setting up your local environment, ensure you have:

- **PHP** 8.4 or 8.5
- **Composer**
- **Node.js & npm** (for building the Vue 3 / Inertia.js dashboard assets)
- **Redis** (optional for basic SQLite tests, required when testing Redis Stream buffering and Lua deduplication)

## Local Development Setup

1. Fork the repository and clone your fork locally:
   ```bash
   git clone https://github.com/justiceroyale1/laravel-webhook-shield.git
   cd laravel-webhook-shield
   ```

2. Install PHP and JavaScript dependencies:
   ```bash
   composer install
   npm install
   ```

## Testing & Quality Checks

This package uses **Pest 4** for testing (via Orchestra Testbench), **PHPStan / Larastan** for static analysis, and **Laravel Pint** for code formatting.

Run the full verification suite before submitting a pull request:

```bash
# Run Pest tests, PHPStan static analysis, and Pint formatting together
composer check
```

You can also run individual commands during development:

```bash
# Run the Pest test suite
composer test

# Run tests with coverage
composer test:coverage

# Run PHPStan static analysis
composer analyse

# Format PHP code with Laravel Pint
composer format
```

## Working on the Monitoring Dashboard

The monitoring dashboard is built with **Vue 3**, **TypeScript**, **Tailwind CSS v4**, and **Inertia.js v2/v3**. Source files live in `resources/` and compile into `dist/` via Vite (`vite.config.ts`).

- For local asset watching during development:
  ```bash
  npm run dev
  ```
- If your changes touch any files in `resources/`, rebuild the pre-compiled package assets and commit the updated `dist/` directory in your pull request:
  ```bash
  npm run build:package
  ```

## Architecture & Coding Standards

Before writing code, review the repository specifications and implementation rules:

- **Rules & Conventions:** [`.specs/rules.md`](.specs/rules.md)
- **Architecture & Specifications:** [`.specs/specs.md`](.specs/specs.md)

Key expectations for all pull requests:

1. **Follow repository structure:** Respect existing namespace and architectural boundaries without introducing unapproved packages or directory structures.
2. **Write tests:** Add Pest unit or feature tests covering any bug fix, verifier, extractor, or buffer/relay behavior.
3. **Update documentation:** If you add configuration options, Artisan flags, or provider integrations, update `README.md` or the relevant guide in `docs/`.
4. **Keep PRs focused:** Submit one logical change per pull request with a clear explanation of the problem and solution.

### AI-Assisted Contributions

AI coding tools were used alongside spec-driven workflows (`.specs/` and `AGENTS.md`) during the development of this package, and their use is welcome for pull requests. Contributors using AI tools remain responsible for reviewing all generated code, adhering to the rules in `AGENTS.md` and `.specs/rules.md`, and ensuring `composer check` passes cleanly.


## Pull Request Workflow

1. **Discuss major changes first:** Open an issue before starting work on new architectural features, buffer drivers, or breaking configuration changes.
2. **Branch from `main`:** Use a clear branch name such as `fix/lua-stream-claim` or `feat/paystack-verifier`.
3. **Verify everything passes:** Confirm `composer check` (and `npm run build:package`, if UI files changed) passes cleanly before opening your PR.

## Reporting Bugs & Security Vulnerabilities

- **Bugs & Feature Requests:** Open a GitHub Issue with reproduction steps, PHP/Laravel versions, and your buffer driver (`redis` or `database`).
- **Security Vulnerabilities:** Do **not** open a public issue for security flaws (such as signature bypasses or replay vulnerabilities). Please report them privately to **hello@rogramatic.com** or via GitHub's private vulnerability reporting tab.
