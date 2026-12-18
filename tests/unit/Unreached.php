<?php

namespace ErnestDefoe\Millwright\Tests\unit;

/**
 * Thrown where a test expects an exception and the code under test returned
 * instead. Not $this->fail(): PHPUnit's failure is a RuntimeException, so a
 * `catch (RuntimeException)` around the call would swallow it and the test
 * would pass. This is a LogicException, which none of those catches take.
 */
final class Unreached extends \LogicException
{
}
