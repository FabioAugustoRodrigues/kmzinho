<?php

namespace app\tests\Integration;

use app\database\Connection;
use app\domain\geo\AddressNormalizer;
use app\domain\geo\CnefeCsvReader;
use app\domain\geo\CnefeDownloader;
use app\domain\repository\CnefeRepository;
use app\domain\service\CnefeImportService;
use app\tests\Fixture\CnefeFixture;
use PDO;

/**
 * The merge rules of a CNEFE import, run for real: CSV -> reader ->
 * street tally + cnefe_import_points -> SQL merge -> cnefe_streets /
 * cnefe_addresses. Only the download is left out.
 */
class CnefeImportTest extends DatabaseTestCase
{
    private const HEADER = 'COD_UNICO_ENDERECO;CEP;DSC_LOCALIDADE;NOM_TIPO_SEGLOGR;NOM_TITULO_SEGLOGR;NOM_SEGLOGR;NUM_ENDERECO;DSC_MODIFICADOR;LATITUDE;LONGITUDE;NV_GEO_COORD';

    private const CITY = 3500001;

    private CnefeRepository $repository;
    private string $path;

    protected function setUp(): void
    {
        CnefeFixture::clear();
        $this->repository = new CnefeRepository();
        $this->path = tempnam(sys_get_temp_dir(), 'cnefe');
    }

    protected function tearDown(): void
    {
        CnefeFixture::clear();
        @unlink($this->path);
    }

    public function testMergesApartmentsKeepingOnlyTheMostPreciseLevel(): void
    {
        $this->import([
            '1;13480005;CENTRO;RUA;SENADOR;VERGUEIRO;485;;-22.5600;-47.4000;2',
            '2;13480005;CENTRO;RUA;SENADOR;VERGUEIRO;485;;-22.5610;-47.4010;1',
            '3;13480005;CENTRO;RUA;SENADOR;VERGUEIRO;485;;-22.5604;-47.4004;2',
            '4;13480001;CENTRO;RUA;SENADOR;VERGUEIRO;500;;-22.5620;-47.4020;3',
        ]);

        $street = $this->street('senador vergueiro');
        $this->assertSame('Rua Senador Vergueiro', $street['name']);
        $this->assertSame('Centro', $street['neighborhood']);
        $this->assertSame(2, (int) $street['address_count']);

        // Level 1 beats level 2, even though it came second.
        $this->assertSame(
            ['number' => 485, 'lat' => '-22.5610000', 'lng' => '-47.4010000', 'geo_level' => 1, 'postal_code' => '13480005'],
            $this->address($street['id'], 485)
        );
        $this->assertSame(3, $this->address($street['id'], 500)['geo_level']);
    }

    public function testAveragesPointsOfTheSameBestLevel(): void
    {
        $this->import([
            '1;13480005;CENTRO;RUA;;JOSE;10;;-22.5600;-47.4000;2',
            '2;13480005;CENTRO;RUA;;JOSE;10;;-22.5603;-47.4003;2',
            '3;13480005;CENTRO;RUA;;JOSE;10;;-22.5599;-47.3999;3',
        ]);

        $address = $this->address($this->street('jose')['id'], 10);
        $this->assertSame('-22.5601500', $address['lat']);
        $this->assertSame('-47.4001500', $address['lng']);
    }

    public function testPicksTheMostFrequentNameNeighborhoodAndPostalCode(): void
    {
        $this->import([
            // Same street ("barao campinas" once normalized), spelled two ways.
            '1;13480001;JARDIM;RUA;;BARAO CAMPINAS;10;;-22.56;-47.40;1',
            '2;13480002;CENTRO;RUA;;BARAO DE CAMPINAS;10;;-22.56;-47.40;1',
            '3;13480002;CENTRO;RUA;;BARAO DE CAMPINAS;10;;-22.56;-47.40;1',
            '4;13480002;CENTRO;RUA;BARAO;DE CAMPINAS;10;;-22.56;-47.40;1',
        ]);

        $street = $this->street('barao campinas');
        $this->assertSame('Rua Barao de Campinas', $street['name']);
        $this->assertSame('Centro', $street['neighborhood']);
        $this->assertSame('13480002', $this->address($street['id'], 10)['postal_code']);
    }

    public function testTiesGoToTheValueSeenFirst(): void
    {
        $this->import([
            '1;13480009;JARDIM;RUA;;JOSE;10;;-22.56;-47.40;1',
            '2;13480001;CENTRO;RUA;;JOSE;10;;-22.56;-47.40;1',
        ]);

        $street = $this->street('jose');
        $this->assertSame('Jardim', $street['neighborhood']);
        $this->assertSame('13480009', $this->address($street['id'], 10)['postal_code']);
    }

    public function testKeepsStreetsWithoutUsableNumbers(): void
    {
        $this->import([
            '1;13480005;;RUA;;FLORES;0;SN;-22.5600;-47.4000;1',
            '2;13480005;;RUA;;FLORES;20;;-22.5600;-47.4000;4',
        ]);

        $street = $this->street('flores');
        $this->assertSame('Rua Flores', $street['name']);
        $this->assertSame('', $street['neighborhood']);
        $this->assertSame(0, (int) $street['address_count']);

        // No house numbers at all: no bounds to draw.
        $this->assertNull($this->repository->listCities()[0]['bounds']);
    }

    public function testSameNameWithDifferentTypesAreDifferentStreets(): void
    {
        $this->import([
            '1;13480005;CENTRO;RUA;;ANTONIO CONSELHEIRO;10;;-22.58;-47.42;1',
            '2;13480005;CENTRO;AVENIDA;;ANTONIO CONSELHEIRO;10;;-22.59;-47.43;1',
        ]);

        $this->assertEqualsCanonicalizing(
            ['Rua Antonio Conselheiro', 'Avenida Antonio Conselheiro'],
            array_column($this->repository->findStreets(self::CITY, 'antonio conselheiro'), 'name')
        );
    }

    public function testRecordsTheCityWithItsCountsAndBounds(): void
    {
        $counts = $this->import([
            '1;13480005;CENTRO;RUA;;JOSE;10;;-22.50;-47.40;1',
            '2;13480005;CENTRO;RUA;;JOSE;12;;-22.60;-47.30;1',
            '3;13480005;CENTRO;RUA;;FLORES;0;;-22.60;-47.30;1',
        ]);

        $this->assertSame(['streets' => 2, 'addresses' => 2], $counts);

        $city = $this->repository->listCities()[0];
        $this->assertSame(2, $city['street_count']);
        $this->assertSame(2, $city['address_count']);
        $this->assertEqualsWithDelta(['south' => -22.6, 'west' => -47.4, 'north' => -22.5, 'east' => -47.3], $city['bounds'], 1e-7);
    }

    public function testReimportReplacesTheCity(): void
    {
        $this->import(['1;13480005;CENTRO;RUA;;JOSE;10;;-22.56;-47.40;1']);
        $this->import(['1;13480005;CENTRO;RUA;;MARIA;20;;-22.57;-47.41;1']);

        $this->assertSame([], $this->repository->findStreets(self::CITY, 'jose'));
        $this->assertCount(1, $this->repository->findStreets(self::CITY, 'maria'));
        $this->assertCount(1, $this->repository->listCities());
    }

    public function testLeavesNoStagedRowsBehind(): void
    {
        $this->import(['1;13480005;CENTRO;RUA;;JOSE;10;;-22.56;-47.40;1']);

        $this->assertSame(0, (int) Connection::getConnection()->query('SELECT COUNT(*) FROM cnefe_import_points')->fetchColumn());
    }

    public function testClearStagingOnlyTouchesItsCity(): void
    {
        $point = ['street_key' => 0, 'number' => 10, 'lat' => '-22.56', 'lng' => '-47.40', 'geo_level' => 1, 'postal_code' => null];
        $this->repository->stage(self::CITY, [$point]);
        $this->repository->stage(self::CITY + 1, [$point]);

        $this->repository->clearStaging(self::CITY);

        $this->assertSame(
            [self::CITY + 1],
            array_map('intval', Connection::getConnection()->query('SELECT DISTINCT city_code FROM cnefe_import_points')->fetchAll(PDO::FETCH_COLUMN))
        );
    }

    /**
     * @return array{streets: int, addresses: int}
     */
    private function import(array $csvRows): array
    {
        file_put_contents($this->path, self::HEADER . "\n" . implode("\n", $csvRows) . "\n");

        $service = new CnefeImportService(
            $this->createMock(CnefeDownloader::class),
            new CnefeCsvReader(new AddressNormalizer()),
            $this->repository,
            new AddressNormalizer()
        );
        $result = $service->importFile('SP', ['code' => self::CITY, 'name' => 'Teste'], $this->path);

        return ['streets' => $result['streets'], 'addresses' => $result['addresses']];
    }

    private function street(string $nameNormalized): array
    {
        $statement = Connection::getConnection()->prepare(
            'SELECT id, name, neighborhood, address_count FROM cnefe_streets WHERE city_code = ? AND name_normalized = ?'
        );
        $statement->execute([self::CITY, $nameNormalized]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows, "Expected exactly one street '{$nameNormalized}'.");

        return $rows[0];
    }

    private function address(int|string $streetId, int $number): array
    {
        $statement = Connection::getConnection()->prepare(
            'SELECT number, lat, lng, geo_level, postal_code FROM cnefe_addresses WHERE street_id = ? AND number = ?'
        );
        $statement->execute([$streetId, $number]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row, "Expected number {$number}.");

        return ['number' => (int) $row['number'], 'lat' => $row['lat'], 'lng' => $row['lng'],
            'geo_level' => (int) $row['geo_level'], 'postal_code' => $row['postal_code']];
    }
}
