## Description

<!-- Describe what this pull request changes and why it is needed. -->

Fixes # <!-- Optional: link the related issue number -->

## Type of Change

- [ ] Bug fix (non-breaking change fixing an issue)
- [ ] New feature (non-breaking change adding functionality, e.g., provider verifier/extractor)
- [ ] Breaking change (fix or feature causing existing behavior or config to change)
- [ ] Dashboard / UI update (`resources/` & `dist/`)
- [ ] Documentation update (`README.md`, `docs/`, etc.)

## Checklist

- [ ] I have read [`.specs/rules.md`](.specs/rules.md) and followed the repository's architecture and coding standards.
- [ ] I have added or updated **Pest** tests covering my changes.
- [ ] `composer check` (Pest, PHPStan, and Laravel Pint) passes locally without errors.
- [ ] If I modified files in `resources/`, I ran `npm run build:package` and committed the updated `dist/` assets.
- [ ] I have updated `README.md` or `docs/` if configuration keys, Artisan commands, or public APIs changed.
