# Laravel Webhook Shield — Agent Rules

These rules apply to all implementation work in this repository. They supplement the complete technical specification in [`specs.md`](specs.md).

1. Treat the repository root as the Composer package root.
2. Do not create a nested `webhook-shield/` package directory.
3. Do not create or maintain a separate distribution repository.
4. Do not introduce subtree-splitting workflows.
5. Use Orchestra Testbench instead of a full Laravel host application for package testing.
6. Keep the package compatible with the explicitly supported Laravel and PHP versions.
7. Use strict TDD: Red → Green → Refactor.
8. Write tests before implementation.
9. Enforce the Domain, Application, Infrastructure, and Presentation boundaries.
10. Use Laravel conventions where appropriate.
11. Keep compiled frontend assets in the repository's root `dist/` directory.
12. Ensure the dashboard does not depend on the consuming application's Vite build.
13. Do not claim tests or checks pass unless they have actually been executed.
14. Do not introduce unnecessary dependencies.
15. Do not silently change the public API or configuration contract.
16. Document architectural decisions and important trade-offs.
17. Stop after each implementation batch and wait for human review.
18. Centralize domain lifecycle validation in the entity or domain status API. Do not add a separate, method-specific implementation of the same transition check when an existing transition method can be used.
19. Prefer `transitionTo()` or another existing domain transition method for lifecycle changes; replay and retry operations must use the same rules as processing, delivery, failure, and dead-letter transitions.
20. Make infrastructure table names configurable through package configuration. Migrations and Eloquent models must read the same configured event and attempt table names, including foreign-key references.
21. Do not create a separate helper class or abstraction unless it adds a clear, reusable responsibility. Keep simple query construction inline in the repository or query implementation.
22. Do not hard-code domain state strings in infrastructure queries. Map or derive database values through the corresponding enum or domain status API.
23. Use indexes deliberately: use composite indexes when they match the query columns and ordering; use unique constraints only when uniqueness is a true data-integrity requirement, such as source plus idempotency key. Do not assume attempt numbers must be unique unless the domain explicitly requires that invariant.
24. Before adding an implementation class, check whether an existing entity, contract, query, or repository already provides the responsibility.
25. Add or update tests for corrections and architectural decisions before considering them complete.
26. Tests must derive configured table names, column names, and other configurable infrastructure values from the package configuration; never assume the default names when configuration may override them.
27. Do not add uniqueness constraints to retry or replay attempt records based only on `attempt_number`; an attempt number identifies sequence within an event, but uniqueness must be defined explicitly only when the domain or persistence invariant requires it.
28. Never add `Co-authored-by: Copilot` or any Copilot attribution trailer to commit messages.
29. Do not include implementation batch numbers or other internal planning references in commit messages. Write commit titles that describe the functional change directly.
30. Never create a Git worktree without explicit user instruction. Perform all repository work in the current repository root unless the user explicitly asks for a worktree.
31. Use typed enums or domain/application value objects for state and outcome sets instead of primitive string literals. Do not introduce public string status fields or repeated match/switch strings when an existing enum or status API represents that state. New states and outcomes must be centralized in one enum or domain status API.
32. Keep methods small and flat. Replace bloated methods or deeply nested try/catch and conditional blocks with an appropriate design pattern, such as staged operations, a pipeline, a command/result pattern, or extracted stage classes. Do not add forwarding helpers solely to reduce line count; each stage must have a clear responsibility and centralized exception/logging behavior.
33. PHP functions and methods must not use an untyped iterable return such as bare `array` when the element or array-shape types are knowable.
34. Do not scatter provider, protocol, or package header names as string literals.
35. Centralize built-in webhook source names in a typed enum or shared source API. Do not scatter 'stripe', 'github', 'shopify', or other built-in source identifiers across implementation and tests. Custom source names remain dynamic, but built-in names must use the shared source API. Centralize webhook and package header names in a typed enum or equivalent shared constant API, and use that API in configuration, verifiers, extractors, controllers, and tests. Add precise PHPDoc/PHPStan types, including array shapes or keyed/list generics, for arrays returned across tests, contracts, actions, and infrastructure code.
36. Put enum-based state checks on the appropriate enum or existing domain/status API method. Before introducing an enum check, look for or add a semantic method on the enum/entity (for example, replay eligibility or processing eligibility) instead of scattering repeated `match`, `in_array`, or status-list comparisons across application or infrastructure code.
37. Centralize cache and rate-limiter keys in a typed enum or shared key API. Do not construct package cache-key prefixes or key suffixes repeatedly in application or infrastructure code; use one key API for ID-, source-, and bulk-operation-specific keys.
38. Always give database indexes an explicit stable name. This applies to `$table->index(...)`, `$table->unique(...)`, and every composite or secondary index; do not rely on framework-generated index names.
