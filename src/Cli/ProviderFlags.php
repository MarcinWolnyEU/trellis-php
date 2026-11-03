<?php

declare(strict_types=1);

namespace Trellis\Cli;

use Trellis\Contract\CloneEvidence;
use Trellis\Contract\Config;
use Trellis\Contract\Schema\Issues;
use Trellis\Providers\Capabilities;

/**
 * Port of src/cli/provider-flags.ts — `--provider` flag translation (SPEC
 * §16.4, trellis-5ee9), the CLI's minimal provider-selection surface.
 *
 * Pure data shaping plus fail-fast validation, nothing else: the repeatable
 * flag values translate into exactly the declarative `providers` block the
 * core configuration accepts (`Config::providerSelection()`) — no CLI-side
 * planning, execution or policy evaluation. The supported-provider
 * vocabulary is read from the core capability table
 * (`Capabilities::supportedProviderIds()`) and the core selection schema has
 * the final word, so the flag surface and the core can never drift apart.
 * Bad selections are actionable operational errors (exit 1, SPEC §16.3)
 * raised before any measurement runs. The flag surface carries no
 * per-provider request data: jscpd selects its match mode and every other
 * provider's richer request (deptrac rules, dead-code-detector reachability)
 * lives in the providers block of trellis.yaml.
 *
 * PHP provider ids (conventions §6.7): `dead-code-detector`, `deptrac`,
 * `jscpd`, `sonarphp`. In phase 1 every selection resolves to located
 * `unsupported` evidence in the report — the translation itself is unchanged.
 */
final class ProviderFlags
{
    /**
     * Translate repeatable `--provider` flag values into the same declarative
     * `providers` block the core configuration accepts (SPEC §16.4).
     * Duplicate providers and conflicting selections are actionable
     * operational errors; the core's own selection schema has the final word.
     *
     * @param list<string> $selections
     * @return array<string, array<string, mixed>>
     * @throws CliError
     */
    public static function providerSelectionFromFlags(array $selections): array
    {
        $seen = [];
        $selection = [];
        foreach ($selections as $raw) {
            [$id, $request] = self::parseProviderFlag($raw);
            if (isset($seen[$id])) {
                $previous = $seen[$id];

                throw new CliError(
                    $previous === $raw
                        ? "provider \"{$id}\" is selected more than once — pass --provider once per provider"
                        : "conflicting --provider selections for \"{$id}\": \"{$previous}\" and \"{$raw}\" — "
                            . 'pass exactly one selection per provider',
                );
            }
            $seen[$id] = $raw;
            $selection[$id] = $request;
        }
        $validated = Config::providerSelection()->safeParse($selection);
        if (!$validated->success) {
            throw new CliError('invalid --provider selection: ' . Issues::format($validated->issues()));
        }

        /** @var array<string, array<string, mixed>> */
        return $validated->data;
    }

    /**
     * The supported optional-provider ids, sorted — read from the core
     * capability table, never re-declared here.
     *
     * @return list<string>
     */
    public static function supportedProviderIds(): array
    {
        $ids = Capabilities::supportedProviderIds();
        sort($ids, SORT_STRING);

        return $ids;
    }

    /**
     * Parse one `--provider` value into `[id, request]`, rejecting unknown
     * ids, a missing/unknown jscpd match mode and flag options on providers
     * whose requests are declarative.
     *
     * @return array{string, array<string, mixed>}
     * @throws CliError
     */
    private static function parseProviderFlag(string $raw): array
    {
        if ($raw === '') {
            throw new CliError(
                '--provider needs a provider id, optionally with an option: '
                    . '--provider <id[:mode]> (e.g. --provider jscpd:normalized)',
            );
        }
        $separator = strpos($raw, ':');
        $id = $separator === false ? $raw : substr($raw, 0, $separator);
        $option = $separator === false ? null : substr($raw, $separator + 1);
        $supported = self::supportedProviderIds();
        if (!\in_array($id, $supported, true)) {
            throw new CliError(
                "unknown provider \"{$id}\" in --provider {$raw}: supported optional providers are "
                    . implode(', ', $supported) . ' — richer per-provider requests live in the '
                    . 'providers block of trellis.yaml (SPEC §16.4)',
            );
        }
        if ($id !== 'jscpd') {
            // The non-jscpd request shapes are declarative data (architecture
            // rules, reachability entries and surfaces, the gated sonarphp
            // capability): the flag surface carries no options for them.
            if ($option !== null) {
                throw new CliError(
                    "provider \"{$id}\" takes no flag options — its request is declarative; pass "
                        . "--provider {$id} and declare richer requests in the providers block of "
                        . 'trellis.yaml (SPEC §16.4)',
                );
            }

            return [$id, []];
        }
        // One explicit match mode per request (the pinned thresholds are not audit-time knobs, §16.2).
        $modes = CloneEvidence::CLONE_MATCH_MODES;
        if ($option === null) {
            throw new CliError('provider "jscpd" needs a match mode: --provider jscpd:<' . implode('|', $modes) . '>');
        }
        if (!\in_array($option, $modes, true)) {
            throw new CliError("unknown jscpd match mode \"{$option}\": supported modes are " . implode(' | ', $modes));
        }

        return ['jscpd', ['mode' => $option]];
    }
}
