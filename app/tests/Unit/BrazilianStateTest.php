<?php

namespace app\tests\Unit;

use app\domain\geo\BrazilianState;
use PHPUnit\Framework\TestCase;

class BrazilianStateTest extends TestCase
{
    public function testListsTheTwentySevenFederativeUnits(): void
    {
        $codes = BrazilianState::codes();

        $this->assertCount(27, $codes);
        $this->assertSame('AC', $codes[0]);
        $this->assertSame('TO', $codes[26]);
        $this->assertContains('DF', $codes);
    }

    public function testKnowsEachUnitsIbgeCode(): void
    {
        $this->assertSame(35, BrazilianState::ibgeCode('sp'));
        $this->assertSame(53, BrazilianState::ibgeCode('DF'));
        $this->assertNull(BrazilianState::ibgeCode('XX'));

        foreach (BrazilianState::codes() as $code) {
            $this->assertNotNull(BrazilianState::ibgeCode($code), "{$code} has no IBGE code");
        }
    }
}
