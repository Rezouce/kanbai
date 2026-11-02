# Domain

Pure business rules (no Symfony, no Doctrine, no HTTP): value objects, enums,
policies and invariants such as "a blocked task cannot change status".

Code here must be framework-agnostic and unit-testable with plain PHPUnit
(`tests/Unit/<Module>`). See `docs/architecture.md`.
