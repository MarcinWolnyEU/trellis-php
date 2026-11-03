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

### jscpd — complete

- provenance: mode exact · tool 5.2.1 · adapter 0.1.0
- coverage: analyzed 24 of 24 selected files (production 24)
- clone evidence: 11 pairs (exact: 11 · normalized: 0 · near: 0) · 1 group — provider pairs and native clone groups are distinct units, never summed
- match modes: exact = identical text · normalized = renamed identifiers · near = similar text (pair-only, never grouped)
- metrics: provider.jscpd.duplication.clone-pairs = 11
- provider findings (10 of 12):
  - `provider.jscpd.clone-pair` src/Clone00A.php:1-13 — jscpd exact clone pair
  - `provider.jscpd.clone-pair` src/Clone01A.php:1-13 — jscpd exact clone pair
  - `provider.jscpd.clone-pair` src/Clone02A.php:1-13 — jscpd exact clone pair
  - `provider.jscpd.clone-pair` src/Clone03A.php:1-13 — jscpd exact clone pair
  - `provider.jscpd.clone-pair` src/Clone04A.php:1-13 — jscpd exact clone pair
  - `provider.jscpd.clone-pair` src/Clone05A.php:1-13 — jscpd exact clone pair
  - `provider.jscpd.clone-pair` src/Clone06A.php:1-13 — jscpd exact clone pair
  - `provider.jscpd.clone-pair` src/Clone07A.php:1-13 — jscpd exact clone pair
  - `provider.jscpd.clone-pair` src/Clone08A.php:1-13 — jscpd exact clone pair
  - `provider.jscpd.clone-pair` src/Clone09A.php:1-13 — jscpd exact clone pair

Full evidence: the JSON report carries every analysis's selection, clone members, diagnostics and metrics.