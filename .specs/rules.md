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
