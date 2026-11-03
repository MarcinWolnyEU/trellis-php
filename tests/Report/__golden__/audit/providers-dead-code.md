# trellis audit — fixture-clone-pair

**sloppiness index 16/100 · lower is better · scoring 0.2.0-provisional** · completeness: complete

## Source coverage

| scope | files | sloc | note |
|---|---|---|---|
| production | 2 | 26 |  |
| test | 0 | 0 |  |

## Score contributions

Every point traces to raw metrics on this report (SPEC §7).

| dimension | points | traceable metrics |
|---|---|---|
| complexity-erosion | 0 | erosion.eroded-count.production, erosion.eroded-share.production |
| duplication | 16 | duplication.density.production, duplication.groups.production |
| import-cycle | 0 | import-cycle.density, import-cycle.groups |

## Metrics

| metric | value |
|---|---|
| complexity.cc.max.production | 10 cc |
| complexity.cc.max.test | n/a |
| complexity.cc.p50.production | 10 cc |
| complexity.cc.p50.test | n/a |
| complexity.cc.p90.production | 10 cc |
| complexity.cc.p90.test | n/a |
| complexity.functions.production | 2 |
| complexity.functions.test | 0 |
| complexity.nesting.max.production | 1 depth |
| complexity.nesting.max.test | 0 depth |
| duplication.density.production | 1 ratio (26/26) |
| duplication.density.test | n/a |
| duplication.duplicated-lines.production | 26 lines |
| duplication.duplicated-lines.test | 0 lines |
| duplication.groups.production | 1 |
| duplication.groups.test | 0 |
| erosion.eroded-count.production | 0 |
| erosion.eroded-count.test | 0 |
| erosion.eroded-share.production | 0 ratio |
| erosion.eroded-share.test | n/a |
| erosion.mass.production | 40.8 mass |
| erosion.mass.test | 0 mass |
| graph.edges.external | 0 |
| graph.edges.local | 0 |
| graph.edges.unresolved | 0 |
| graph.files | 2 |
| import-cycle.density | 0 ratio (0/2) |
| import-cycle.groups | 0 |
| import-cycle.modules | 0 |

## Hotspots (top 1 of 1)

| kind | location | summary |
|---|---|---|
| duplication.clone-group | src/CloneA.php:1-13 | 2 copies of 105 normalized tokens |

## Safeguards

Configuration evidence only — safeguards never enter the sloppiness index (SPEC §5.5).

| safeguard | evidence | locations | notes |
|---|---|---|---|
| pre-commit-hook | absent |  |  |
| agent-hooks | absent |  |  |
| lint-script | absent |  |  |
| typecheck-script | absent |  |  |
| test-script | absent |  |  |
| coverage-budget | absent |  |  |
| file-size-budget | absent |  |  |
| duplication-budget | absent |  |  |

## Provider analyses (optional engineering evidence — never folded into the score)

Evidence: complete — every carried analysis ran over its full selection.

Evidence completeness is independent of score completeness; advisory analyses never enter the sloppiness index or its contributions (SPEC §16.5).

### dead-code-detector — complete

- provenance: mode contextual · tool 0.13.0 · adapter 0.1.0
- coverage: analyzed 2 of 2 selected files (production 2)
- metrics: provider.dead-code-detector.candidates.total = 2 · provider.dead-code-detector.context.assumptions = 4
- provider findings (2 of 2):
  - `provider.dead-code-detector.unused-file` src/CloneA.php:1 — unreferenced file candidate 'src/CloneA.php' under the declared context — never confirmed dead code
  - `provider.dead-code-detector.unused-file` src/CloneB.php:1 — unreferenced file candidate 'src/CloneB.php' under the declared context — never confirmed dead code

Full evidence: the JSON report carries every analysis's selection, clone members, diagnostics and metrics.