<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * One open group, block or case of the script {@see ScriptDoubts} reads (no upstream file; round 19): what it needs to know about the
 * statements in it. Mutable on purpose: it is the state of a one-pass scan.
 */
final class DoubtFrame
{
    /** The statements read in it. */
    public int $stmts = 0;
    /** Whether they are joined by `&&` and `|` only. */
    public bool $clean = true;
    /** Whether a group, block or case is among them. */
    public bool $nested = false;
    /** The operator that followed the last segment read in it. */
    public string $join = '';
    /** @var list<string> the statements */
    public array $texts = [];
    /** Whether the last statement runs only because of an `&&`, `||` or a pipeline stage before it. */
    public bool $cond = false;
    /** Whether a `||` is in the list being read. */
    public bool $or = false;
    /** Whether the whole frame runs only if something else decided so (the body of a block or an arm, or of a conditional statement). */
    public bool $ctx = false;
    /** Whether the last statement cannot decide whether a check after its `&&` runs ({@see ScriptDoubts::harmless()}). */
    public bool $safe = false;
    /** Whether the last statement is a test that depends on the environment ({@see OpaqueGuards}): what follows its `||` is a guarded check. */
    public bool $guard = false;
    /** Whether the frame is the body of an opaque guard: what it assigns takes its value from the environment. */
    public bool $guarded = false;
    /** Whether the operator before the last statement was an `&&` or `||` that follows an opaque guard. */
    public bool $afterGuard = false;

    /** Whether the frame is the body of a function (what it does runs where the function is called) or in one. */
    public bool $function = false;
    /** The line of the script the frame was opened on. */
    public int $line = 0;
    /** The status the last statement is known to have: `0` (`true`, `:`), `nz` (`false`) or `` (not known). */
    public string $status = '';
    /** Whether the frame is an `if` that runs when the statement it is does: the checks of its branches are read together ({@see ScriptDoubts}). */
    public bool $branching = false;
    /** Whether it has an `else`. */
    public bool $hasElse = false;
    /** @var list<array<string, true>> the kinds of the checks read in each branch of a branching `if` */
    public array $branches = [[]];

    /** @param string $kind `top`, `sub`, `brace`, `block` or `case` */
    public function __construct(public readonly string $kind) {}
}
