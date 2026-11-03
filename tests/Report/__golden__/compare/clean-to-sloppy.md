# trellis compare — fixture-clean → fixture-sloppy

comparable: yes — measurement semantics match (SPEC §3.5)
caveat (configuration-unverifiable): audit configurations were not supplied: configuration compatibility could not be verified
caveat (source-scope-changed): source coverage differs between the two reports: the compared populations are not identical

## Index

| baseline | current | delta |
| --- | --- | --- |
| 0/100 | 54/100 | +54 |

Lower is better · scoring 0.2.0-provisional.

## Metric deltas (15 changed of 29)

| metric | baseline | current | delta |
| --- | --- | --- | --- |
| complexity.cc.max.production | 2 | 12 | +10 |
| complexity.cc.p50.production | 2 | 10 | +8 |
| complexity.cc.p90.production | 2 | 12 | +10 |
| complexity.functions.production | 1 | 3 | +2 |
| duplication.density.production | 0 | 0.3881 | +0.3881 |
| duplication.density.test | 0 | not-applicable | — |
| duplication.duplicated-lines.production | 0 | 26 | +26 |
| duplication.groups.production | 0 | 1 | +1 |
| erosion.eroded-count.production | 0 | 1 | +1 |
| erosion.eroded-share.production | 0 | 0.4415 | +0.4415 |
| … | | | +5 more |

## Findings

4 new · 0 resolved · 0 persistent

### New (4)

| kind | location | summary |
| --- | --- | --- |
| complexity.hotspot | src/Tangled.php:3-39 | CC 12, mass 30.602, nesting 1, SLOC 37 |
| duplication.clone-group | src/CloneA.php:1-13 | 2 copies of 105 normalized tokens |
| duplication.clone-group | src/Tangled.php:20-32 | 2 copies of 105 normalized tokens |
| import-cycle | src/CycA.php:5 | runtime import cycle over 2 module(s): src/CycA.php → src/CycB.php → src/CycA.php |