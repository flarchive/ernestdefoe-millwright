<?php

namespace ErnestDefoe\Millwright\Tests\Unit;

use ErnestDefoe\Millwright\Plan\Change;
use ErnestDefoe\Millwright\Plan\HandOver;
use PHPUnit\Framework\TestCase;

/** The 2.1 hand-over enables Flarum's Extension Manager in Millwright's place (it stayed off in the rehearsal). */
class HandOverTest extends TestCase
{
    public function test_only_a_plan_that_adds_the_extension_manager_and_removes_millwright_hands_over(): void
    {
        $add = new Change(Change::ADD, 'flarum/extension-manager', null, 'v2.1.0');
        $remove = new Change(Change::REMOVE, 'ernestdefoe/millwright', 'v1.25.12', null);

        $this->assertTrue(HandOver::applies([$add, $remove]));
        $this->assertFalse(HandOver::applies([$add]), 'both enabled would register the same routes twice');
        $this->assertFalse(HandOver::applies([$remove]));
    }

    public function test_the_extension_manager_takes_millwrights_place_once(): void
    {
        $this->assertSame(['flarum-tags', 'flarum-extension-manager'], HandOver::enabled(['flarum-tags', 'ernestdefoe-millwright']));
        $this->assertSame(['flarum-extension-manager'], HandOver::enabled(['flarum-extension-manager', 'ernestdefoe-millwright']));
    }
}
