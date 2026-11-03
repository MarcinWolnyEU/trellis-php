# trellis compare — fixture-sloppy → fixture-clean

comparable: yes — measurement semantics match (SPEC §3.5)
caveat (configuration-unverifiable): audit configurations were not supplied: configuration compatibility could not be verified
caveat (source-scope-changed): source coverage differs between the two reports: the compared populations are not identical

## Index

| baseline | current | delta |
| --- | --- | --- |
| 54/100 | 41.25/100 | -12.75 |

Lower is better · scoring 0.2.0-provisional.

## Metric deltas (20 changed of 35)

| metric | baseline | current | delta |
| --- | --- | --- | --- |
| … | | | +50 more |

## Findings

1 new · 4 resolved · 0 persistent

### New (1)

| kind | location | summary |
| --- | --- | --- |
| … | | +2 more |
### Resolved (4)

| kind | location | summary |
| --- | --- | --- |
| complexity.hotspot | src/Tangled.php:3-39 | CC 12, mass 30.602, nesting 1, SLOC 37 |
| duplication.clone-group | src/CloneA.php:1-13 | 2 copies of 105 normalized tokens |
| duplication.clone-group | src/Tangled.php:20-32 | 2 copies of 105 normalized tokens |
| … | | +5 more |