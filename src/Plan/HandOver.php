<?php

namespace ErnestDefoe\Millwright\Plan;

/**
 * The run that replaces Millwright with Flarum's Extension Manager (2.1).
 *
 * Its swap removes Millwright's files, so from the next request only the
 * Extension Manager can carry the run on (it reads storage/millwright and
 * answers Millwright's routes), and only if it is enabled. Flarum does not
 * enable a newly installed extension, so the swap step enables it, in place of
 * Millwright, before the forum reopens (2.1.0-beta.3 rehearsal: it stayed off).
 */
class HandOver
{
    public const MILLWRIGHT = 'ernestdefoe/millwright';

    public const MILLWRIGHT_ID = 'ernestdefoe-millwright';

    public const EXTENSION_MANAGER = 'flarum/extension-manager';

    public const EXTENSION_MANAGER_ID = 'flarum-extension-manager';

    /** @param list<Change> $plan */
    public static function applies(array $plan): bool
    {
        $adds = $removes = false;

        foreach ($plan as $change) {
            $adds = $adds || ($change->package === self::EXTENSION_MANAGER && $change->op !== Change::REMOVE);
            $removes = $removes || ($change->package === self::MILLWRIGHT && $change->op === Change::REMOVE);
        }

        return $adds && $removes;
    }

    /**
     * @param list<string> $enabled the extensions_enabled setting
     * @return list<string>
     */
    public static function enabled(array $enabled): array
    {
        $enabled = array_values(array_filter($enabled, fn ($id) => $id !== self::MILLWRIGHT_ID));

        if (! in_array(self::EXTENSION_MANAGER_ID, $enabled, true)) {
            $enabled[] = self::EXTENSION_MANAGER_ID;
        }

        return $enabled;
    }
}
