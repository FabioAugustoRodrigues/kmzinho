<?php

namespace app\tests\Unit;

use app\domain\geo\AddressNormalizer;
use app\domain\geo\CnefeCsvReader;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The reader only cleans rows; merging them is CnefeRepository's job (see
 * Integration\CnefeImportTest).
 */
class CnefeCsvReaderTest extends TestCase
{
    /** Real CNEFE header, trimmed of columns the reader does not use. */
    private const HEADER = 'COD_UNICO_ENDERECO;CEP;DSC_LOCALIDADE;NOM_TIPO_SEGLOGR;NOM_TITULO_SEGLOGR;NOM_SEGLOGR;NUM_ENDERECO;DSC_MODIFICADOR;LATITUDE;LONGITUDE;NV_GEO_COORD';

    private string $path;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'cnefe');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public function testCleansARow(): void
    {
        $rows = $this->read(['1;13480005;VILA SAO JOAO;RUA;SENADOR;VERGUEIRO;485;;-22.5600;-47.4000;1']);

        $this->assertSame([[
            'number' => 485,
            'lat' => '-22.5600',
            'lng' => '-47.4000',
            'geo_level' => 1,
            'postal_code' => '13480005',
            'street_type' => 'rua',
            'name_normalized' => 'senador vergueiro',
            'name' => 'Rua Senador Vergueiro',
            'neighborhood' => 'Vila Sao Joao',
        ]], $rows);
    }

    public function testKeepsApartmentsOfTheSameNumberAsSeparateRows(): void
    {
        $rows = $this->read([
            '1;13480005;CENTRO;RUA;SENADOR;VERGUEIRO;485;;-22.5600;-47.4000;1',
            '2;13480005;CENTRO;RUA;SENADOR;VERGUEIRO;485;;-22.5602;-47.4002;2',
        ]);

        $this->assertSame([485, 485], array_column($rows, 'number'));
    }

    public function testRowsWithoutAUsableNumberStillNameTheStreet(): void
    {
        $rows = $this->read([
            '1;13480005;JARDIM;RUA;;FLORES;0;SN;-22.5600;-47.4000;1',
            '2;13480005;JARDIM;RUA;;FLORES;20;;-22.5600;-47.4000;4',
            '3;13480005;JARDIM;RUA;;FLORES;30;;;-47.4000;1',
        ]);

        $this->assertCount(3, $rows);
        foreach ($rows as $row) {
            $this->assertSame('Rua Flores', $row['name']);
            $this->assertNull($row['number']);
            $this->assertNull($row['lat']);
            $this->assertNull($row['geo_level']);
        }
    }

    public function testRepeatedStreetsAreCleanedTheSameWay(): void
    {
        $rows = $this->read([
            '1;13480005;CENTRO;RUA;;BARAO DE CAMPINAS;10;;-22.56;-47.40;1',
            '2;13480005;CENTRO;RUA;;BARAO DE CAMPINAS;12;;-22.56;-47.40;1',
            '3;13480005;CENTRO;RUA;;SEM DENOMINACAO;14;;-22.56;-47.40;1',
            '4;13480005;CENTRO;RUA;;SEM DENOMINACAO;16;;-22.56;-47.40;1',
        ]);

        $this->assertCount(2, $rows);
        $this->assertSame($rows[0]['name_normalized'], $rows[1]['name_normalized']);
        $this->assertSame('Rua Barao de Campinas', $rows[1]['name']);
    }

    public function testParsesQuotedFields(): void
    {
        $rows = $this->read(['1;13480005;"VILA; NOVA";RUA;;"JOSE";10;;-22.56;-47.40;1']);

        $this->assertSame('Vila; Nova', $rows[0]['neighborhood']);
        $this->assertSame('Rua Jose', $rows[0]['name']);
    }

    public function testDropsMalformedPostalCodes(): void
    {
        $rows = $this->read(['1;1348;CENTRO;RUA;;JOSE;10;;-22.56;-47.40;1']);

        $this->assertNull($rows[0]['postal_code']);
    }

    public function testIgnoresUnnamedStreets(): void
    {
        $this->assertSame([], $this->read(['1;13480005;CENTRO;RUA;;SEM DENOMINACAO;10;;-22.58;-47.42;1']));
    }

    public function testRejectsFilesThatAreNotCnefe(): void
    {
        file_put_contents($this->path, "a;b;c\n1;2;3\n");

        $this->expectException(RuntimeException::class);

        iterator_to_array((new CnefeCsvReader(new AddressNormalizer()))->rows($this->path));
    }

    private function read(array $rows): array
    {
        file_put_contents($this->path, self::HEADER . "\n" . implode("\n", $rows) . "\n");

        return iterator_to_array((new CnefeCsvReader(new AddressNormalizer()))->rows($this->path), false);
    }
}
