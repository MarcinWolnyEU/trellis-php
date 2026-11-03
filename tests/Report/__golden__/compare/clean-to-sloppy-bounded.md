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
| … | | | +14 more |

## Findings

4 new · 0 resolved · 0 persistent

### New (4)

| kind | location | summary |
| --- | --- | --- |
| complexity.hotspot | src/Tangled.php:3-39 | CC 12, mass 30.602, nesting 1, SLOC 37 |
| … | | +3 more |