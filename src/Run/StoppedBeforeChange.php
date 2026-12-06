<?php

namespace ErnestDefoe\Millwright\Run;

use RuntimeException;

/**
 * A run that stopped before it changed anything: a check of the new Flarum
 * against the forum's extensions found one that would break (Plan\CoreSubclasses).
 *
 * Recorded with its own step, BEFORE_CHANGE, so the page says it stopped while
 * checking, not "during Swapping files in", and offers nothing to undo (rehearse21,
 * 2026-12-06: "Nothing was changed" sat beside an "Undo this update" button).
 */
class StoppedBeforeChange extends RuntimeException
{
    public const STEP = 'before-change';
}
