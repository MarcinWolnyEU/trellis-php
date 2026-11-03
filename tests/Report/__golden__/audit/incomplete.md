# trellis audit — fixture-incomplete

**sloppiness index 92/100 · lower is better · scoring 0.2.0-provisional · PARTIAL (missing analysis is never zero debt)** · completeness: incomplete

## Source coverage

| scope | files | sloc | note |
|---|---|---|---|
| production | 3 | 4 |  |
| test | 0 | 0 |  |

## Score contributions

Every point traces to raw metrics on this report (SPEC §7).

| dimension | points | traceable metrics |
|---|---|---|
| complexity-erosion | 50 | erosion.eroded-count.production, erosion.eroded-share.production |
| duplication | 30 | duplication.density.production, duplication.groups.production |
| import-cycle | 12 | import-cycle.density, import-cycle.groups |

## Metrics

| metric | value |
|---|---|
| complexity.cc.max.production | incomplete — 1 production file(s) produced parse diagnostics; values are partial |
| complexity.cc.max.test | n/a |
| complexity.cc.p50.production | incomplete — 1 production file(s) produced parse diagnostics; values are partial |
| complexity.cc.p50.test | n/a |
| complexity.cc.p90.production | incomplete — 1 production file(s) produced parse diagnostics; values are partial |
| complexity.cc.p90.test | n/a |
| complexity.functions.production | 0 · incomplete — 1 production file(s) produced parse diagnostics; values are partial |
| complexity.functions.test | 0 |
| complexity.nesting.max.production | 0 depth · incomplete — 1 production file(s) produced parse diagnostics; values are partial |
| complexity.nesting.max.test | 0 depth |
| duplication.density.production | 0 ratio · incomplete — 1 production file(s) produced parse diagnostics; values are partial |
| duplication.density.test | n/a |
| duplication.duplicated-lines.production | 0 lines · incomplete — 1 production file(s) produced parse diagnostics; values are partial |
| duplication.duplicated-lines.test | 0 lines |
| duplication.groups.production | 0 · incomplete — 1 production file(s) produced parse diagnostics; values are partial |
| duplication.groups.test | 0 |
| erosion.eroded-count.production | 0 · incomplete — 1 production file(s) produced parse diagnostics; values are partial |
| erosion.eroded-count.test | 0 |
| erosion.eroded-share.production | incomplete — 1 production file(s) produced parse diagnostics; values are partial |
| erosion.eroded-share.test | n/a |
| erosion.mass.production | 0 mass · incomplete — 1 production file(s) produced parse diagnostics; values are partial |
| erosion.mass.test | 0 mass |
| graph.edges.external | 0 |
| graph.edges.local | 2 |
| graph.edges.unresolved | 0 |
| graph.files | 3 |
| import-cycle.density | 0.6667 ratio (2/3) |
| import-cycle.groups | 1 |
| import-cycle.modules | 2 |

## Hotspots (top 1 of 1)

| kind | location | summary |
|---|---|---|
| import-cycle | src/A.php:5 | runtime import cycle over 2 module(s): src/A.php → src/B.php → src/A.php |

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