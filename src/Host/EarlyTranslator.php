<?php

namespace ErnestDefoe\Millwright\Host;

use Flarum\Locale\PrefixedYamlFileLoader;
use Flarum\Locale\Translator;
use Flarum\Locale\TranslatorInterface;
use Symfony\Component\Translation\MessageCatalogueInterface;

/**
 * Millwright's English strings before Flarum boots (no container): Run\Unfinished's
 * notes in the run's log. The page visitors see is fixed English on purpose.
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

        // What the translator reads lazily (the catalogue, symfony/translation's
        // locale data, the formatter's classes), read now: recovery may move the
        // package it was loaded from before the first line is translated.
        $translator->trans('ernestdefoe-millwright.api.run.put_back_resumed');

        return $translator;
    }
}
