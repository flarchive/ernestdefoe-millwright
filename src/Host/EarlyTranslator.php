<?php

namespace ErnestDefoe\Millwright\Host;

use Flarum\Locale\PrefixedYamlFileLoader;
use Flarum\Locale\Translator;
use Flarum\Locale\TranslatorInterface;
use Symfony\Component\Translation\MessageCatalogueInterface;

/**
 * Millwright's English strings, for code that runs before Flarum boots.
 *
 * Run\Unfinished works at the very start of a request, when there is no
 * container and therefore no translator. Its messages go into the run's log and
 * onto the page a visitor sees, so they come from the same locale file as every
 * other message rather than being written a second time in code.
 */
class EarlyTranslator
{
    public static function make(): TranslatorInterface
    {
        $translator = new Translator('en');
        $translator->addLoader('prefixed_yaml', new PrefixedYamlFileLoader());
        $translator->addResource(
            'prefixed_yaml',
            ['file' => dirname(__DIR__, 2).'/resources/locale/en.yml', 'prefix' => ''],
            'en',
            'messages'.MessageCatalogueInterface::INTL_DOMAIN_SUFFIX
        );

        return $translator;
    }
}
