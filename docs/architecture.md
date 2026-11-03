# Architecture

[Back to the README](../README.md)

```
src/
├─ Cli/            # THIN symfony/console commands; delegate to core (SPEC §13.1)
├─ Client/         # SDK over the core (Client static methods)
├─ Audit/          # deterministic core: discover → parse → measure → score → assemble
├─ Analysis/       # native analyzer registry + provenance
├─ Guides/         # bundled, read-only task guidance
├─ Config/         # declarative audit configuration (trellis.yaml)
├─ Contract/       # versioned contracts + the in-house Schema validator
├─ Discovery/      # PHP source discovery → classified workspace inventory
├─ Syntax/         # shared parse layer (nikic/php-parser) + function inventory
├─ Metrics/        # complexity, erosion, duplication, dependency graph/cycles
├─ Safeguards/     # hook/check configuration inspection (non-scoring)
├─ Scoring/        # provisional sloppiness formula (pure)
├─ Report/         # terminal / JSON / markdown renderers
├─ Compare/        # artifact comparison + declarative failure policies
├─ Store/          # OPTIONAL PDO SQLite history (append-only migrations)
├─ History/        # history dashboard projection
├─ Fleet/          # OPTIONAL targets.yaml orchestration over the same core
├─ Providers/      # provider capability table (adapters: phase 2, unscored)
├─ Standards/      # canonical-config drift + brand check (separate capability)
├─ Support/        # Json / Path / Num helpers with JS-compatible output
└─ Version.php     # Trellis\Version::VERSION
```

Every namespace is the peer of the upstream `src/<kebab>/` module of the
same name (see the [parity document](ts-php-parity.md)). All behavior lives
in the core; `src/Cli/` and `src/Client/` are thin pass-throughs
(**api>cli>sdk**, SPEC §13.1). `bin/trellis` locates Composer's autoloader
and runs `Trellis\Cli\Main`; the CLI alone tunes process state
(`memory_limit`, cycle collector).

See [`docs/architecture.mmd`](architecture.mmd) for the module graph and
[`docs/corpus-validation.md`](corpus-validation.md) for the fixed-corpus
score-behavior and performance record.
