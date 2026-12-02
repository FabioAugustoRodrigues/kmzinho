<?php

namespace app\tests\Unit;

use app\domain\geo\CnefeStreetTally;
use PHPUnit\Framework\TestCase;

class CnefeStreetTallyTest extends TestCase
{
    public function testGivesEachStreetAKeyInOrderOfFirstAppearance(): void
    {
        $tally = new CnefeStreetTally();

        $this->assertSame(0, $tally->add($this->row('rua', 'jose')));
        $this->assertSame(1, $tally->add($this->row('avenida', 'jose')));
        $this->assertSame(0, $tally->add($this->row('rua', 'jose')));
        $this->assertSame(2, $tally->add($this->row('rua', 'maria')));

        $this->assertSame([0, 1, 2], array_column($tally->streets(), 'key'));
    }

    public function testPicksTheMostFrequentNameAndNeighborhood(): void
    {
        $tally = new CnefeStreetTally();
        $tally->add($this->row('rua', 'barao campinas', 'Rua Barao Campinas', 'Jardim'));
        $tally->add($this->row('rua', 'barao campinas', 'Rua Barao de Campinas', 'Centro'));
        $tally->add($this->row('rua', 'barao campinas', 'Rua Barao de Campinas', 'Centro'));

        $street = $tally->streets()[0];
        $this->assertSame('Rua Barao de Campinas', $street['name']);
        $this->assertSame('Centro', $street['neighborhood']);
        $this->assertSame('barao campinas', $street['name_normalized']);
        $this->assertSame('rua', $street['street_type']);
    }

    public function testTiesGoToTheValueSeenFirst(): void
    {
        $tally = new CnefeStreetTally();
        $tally->add($this->row('rua', 'jose', 'Rua Jose', 'Jardim'));
        $tally->add($this->row('rua', 'jose', 'Rua Jose', 'Centro'));

        $this->assertSame('Jardim', $tally->streets()[0]['neighborhood']);
    }

    public function testEmptyNeighborhoodsDoNotVote(): void
    {
        $tally = new CnefeStreetTally();
        $tally->add($this->row('rua', 'jose', 'Rua Jose', ''));
        $tally->add($this->row('rua', 'jose', 'Rua Jose', ''));
        $tally->add($this->row('rua', 'jose', 'Rua Jose', 'Centro'));

        $this->assertSame('Centro', $tally->streets()[0]['neighborhood']);
    }

    public function testStreetWithoutAnyNeighborhood(): void
    {
        $tally = new CnefeStreetTally();
        $tally->add($this->row('rua', 'jose', 'Rua Jose', ''));

        $this->assertSame('', $tally->streets()[0]['neighborhood']);
    }

    private function row(string $type, string $normalized, string $name = 'Rua X', string $neighborhood = 'Centro'): array
    {
        return ['street_type' => $type, 'name_normalized' => $normalized, 'name' => $name, 'neighborhood' => $neighborhood];
    }
}
