# Optional quality evidence

[Back to the README](../README.md)

A default `trellis audit /path/to/project` runs native structural analysis.
It needs no Git, credentials, target dependencies or optional tool. The
0–100 sloppiness index remains exclusively native; lower is better.

Upstream trellis adds optional, pinned local tools as unscored evidence
(SPEC §16). trellis-php ports that contract in two phases:

- **Phase 1 (this release line): seams only.** The provider ids,
  `trellis.yaml` blocks, `--provider` flag, `policy.requireEvidence`, the
  report's evidence area, evidence comparison, and the terminal / Markdown /
  JSON renderings are ported. No adapter is delivered, so every requested
  provider resolves to located `unsupported` evidence. Nothing is staged,
  launched or written for a request.
- **Phase 2: adapters.** Each adapter that ships flips its capability to
  `delivered` and produces real evidence (see [below](#what-phase-2-adds)).

## Provider status

| Provider id | Peer of | Request | Phase-1 state |
| --- | --- | --- | --- |
| `jscpd` | jscpd (supports PHP) | `jscpd:exact`, `jscpd:normalized`, `jscpd:near` | `unsupported`: adapter not delivered in trellis-php phase 1 |
| `deptrac` | dependency-cruiser | declarative architecture rules (below) | `unsupported`: adapter not delivered in trellis-php phase 1 |
| `dead-code-detector` | Knip (shipmonk/dead-code-detector) | declarative entries, public surfaces and tests | `unsupported`: adapter not delivered in trellis-php phase 1 |
| `sonarphp` | SonarJS | `sonarphp` | `unsupported` and deferred: gated like upstream SonarJS; decision record in [contract §6](parity/contract.md) |

Upstream's ids (`dependency-cruiser`, `knip`, `sonarjs`) are unknown keys in
trellis-php and fail configuration loading (exit 1).

## Select and require evidence

```bash
trellis audit /path/to/project --provider jscpd:normalized --json
trellis audit /path/to/project --provider deptrac --md --out evidence.md
```

Richer requests live in the project's `trellis.yaml`, with upstream's
request shapes:

```yaml
providers:
  jscpd:
    mode: exact
  dead-code-detector:
    entries: [bin/console]
    public: [{path: src/Kernel.php}]
    tests: roots
  deptrac:
    rules:
      - kind: boundary
        name: domain-does-not-depend-on-http
        allowance: forbidden
        edges: [runtime]
        from: {path: '^src/Domain/'}
        to: {path: '^src/Http/'}
      - kind: cycle
        name: runtime-cycles
        edges: [runtime]
policy:
  requireEvidence: [deptrac]
```

A `--provider` flag applies per provider over the `providers` block: a
flagged provider uses the flag's request, others keep their file entry.
`dead-code-detector` `public` export names must be PHP identifiers.
Architecture selectors are regular expressions, validated when the
configuration loads.

In phase 1:

- an advisory request exits `0`; the report's `evidence.completeness` is
  `incomplete`, while `score.partial` and the report `completeness` are
  unchanged;
- requiring any provider exits `2` with the report emitted; the policy
  result carries the reason code `requirement-evidence-unsupported` and
  stderr names the unsupported analysis — a required capability cannot be
  satisfied until its adapter ships;
- invalid configuration exits `1`.

Never interpret an `unsupported` provider as zero findings.

## Save, compare and use the SDK

```bash
trellis audit /path/to/project --provider jscpd:exact --json --out before.json
trellis audit /path/to/project --provider jscpd:exact --json --out after.json
trellis compare before.json after.json --json
```

```php
use Trellis\Client\Client;
use Trellis\Contract\Config;

$config = Config::auditConfig()->parse([
    'providers' => ['jscpd' => ['mode' => 'normalized']],
]);
$result = Client::audit('/path/to/project', ['config' => $config]);
foreach ($result['report']['evidence']['analyses'] ?? [] as $analysis) {
    echo $analysis['provider']['id'], ': ', $analysis['state'], "\n";
}
```

The SDK takes provider requests through `config` (a configuration parsed
with `Config::auditConfig()`, as `trellis.yaml` would be) or `configPath`;
it is the same block the CLI flag translates into. Fleet uses each target's own
configuration and the same policy assessment.

Missing provider evidence in a report reads as `unrequested`. Provider
version, option or scope changes make evidence noncomparable without
fragmenting compatible native score history; native analyzer or scoring
changes still fail closed.

## What phase 2 adds

For each adapter, phase 2 must deliver what upstream's adapters deliver,
under the unchanged §16 boundary:

- **Prepared, pinned tools.** A tool manifest pins each artifact and its
  digests; tools are resolved only from an operator-prepared local
  installation, never from `PATH` and never downloaded at audit time.
- **Controlled execution.** A fixed-argv process runner with explicit
  environment, wall-time and output limits, over an isolated, content-
  fingerprinted source snapshot in trellis-owned temporary storage with
  cleanup. No target scripts, executable target configuration or arbitrary
  command strings. A native-only audit still creates no scratch.
- **Validated evidence.** Raw tool output is schema-validated before it
  becomes evidence; observed coverage is asserted from the tool's own
  output, never inferred from its exit status. Empty or partial passes are
  located `incomplete`, never clean.
- **Per-adapter semantics:**
  - `jscpd`: exact / normalized / near clone evidence with trellis-owned
    line accounting and PHP-appropriate pinned thresholds;
  - `deptrac`: violations of the declared architecture rules, runtime and
    type-only edges distinguished, from a trellis-generated deptrac
    configuration (a target's own `deptrac.yaml` is never trusted);
  - `dead-code-detector`: contextual reachability candidates under the
    declared entries, public surfaces and test participation, never
    confirmed dead code;
  - `sonarphp`: only after a recorded clearance of distribution, licence and
    metric interface, with its own control set.
- **Tests and acceptance.** The deferred upstream real-binary,
  cancellation, reachability and cross-provider tests, plus an executed
  acceptance record per supported platform.

Provider evidence stays unscored in phase 2 as well; promoting a provider
into the score would need a separately versioned calibration.

## Interpret scope and trust

Clone pairs, equivalence groups and raw tool percentages are different
quantities; a future jscpd adapter never replaces native scoring.
Architecture evidence covers declared rules only; an empty violation list
does not prove overall architectural quality. Missing reachability context
cannot establish dead code.

This profile adds no composite quality score, co-change mining, target
verification execution or remediation. See
[SPEC §16](../SPEC.md#16-optional-quality-evidence-providers-integration-contract--plan-pl-43c5)
for the contract and the [parity document](ts-php-parity.md) for the open
items.
