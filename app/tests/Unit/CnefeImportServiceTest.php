<?php

namespace app\tests\Unit;

use app\domain\geo\AddressNormalizer;
use app\domain\geo\CnefeCsvReader;
use app\domain\geo\CnefeDownloader;
use app\domain\repository\CnefeRepository;
use app\domain\service\CnefeImportService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * What a batch imports and how a single city cleans up after itself.
 * Downloads and the database are mocked; the merge itself is covered by
 * Integration\CnefeImportTest.
 */
class CnefeImportServiceTest extends TestCase
{
    private const MUNICIPALITIES = [
        ['code' => 3500105, 'name' => 'Adamantina'],
        ['code' => 3500204, 'name' => 'Adolfo'],
        ['code' => 3526902, 'name' => 'Limeira'],
    ];

    private CnefeDownloader&MockObject $downloader;
    private CnefeRepository&MockObject $repository;
    private CnefeImportService $service;

    protected function setUp(): void
    {
        $this->downloader = $this->createMock(CnefeDownloader::class);
        $this->downloader->method('listMunicipalities')->willReturn(self::MUNICIPALITIES);
        $this->downloader->method('fetchCsv')->willReturnCallback(fn (string $state, int $code) => "/tmp/{$code}.csv");

        $reader = $this->createMock(CnefeCsvReader::class);
        $reader->method('rows')->willReturnCallback(fn () => yield from []);

        $this->repository = $this->createMock(CnefeRepository::class);

        $this->service = new CnefeImportService($this->downloader, $reader, $this->repository, new AddressNormalizer());
    }

    public function testEveryMunicipalityIsPendingWhenNothingWasImported(): void
    {
        $this->repository->method('importedCityCodes')->willReturn([]);

        $result = $this->service->pendingMunicipalities('SP');

        $this->assertSame([3500105, 3500204, 3526902], array_column($result['pending'], 'code'));
        $this->assertSame(0, $result['skipped']);
    }

    public function testCitiesAlreadyImportedAreSkippedSoABatchCanResume(): void
    {
        $this->repository->method('importedCityCodes')->willReturn([3500105, 3526902, 9999999]);

        $this->assertSame(
            ['pending' => [['code' => 3500204, 'name' => 'Adolfo', 'size' => 0]], 'skipped' => 2],
            $this->service->pendingMunicipalities('SP')
        );
    }

    public function testForceMakesEveryMunicipalityPending(): void
    {
        $this->repository->expects($this->never())->method('importedCityCodes');

        $this->assertCount(3, $this->service->pendingMunicipalities('SP', force: true)['pending']);
    }

    public function testBiggestFilesComeFirst(): void
    {
        $this->repository->method('importedCityCodes')->willReturn([]);
        $this->downloader->method('zipSizes')->willReturn([3500105 => 1000, 3526902 => 3_400_000]);

        $this->assertSame(
            [['code' => 3526902, 'size' => 3_400_000], ['code' => 3500105, 'size' => 1000], ['code' => 3500204, 'size' => 0]],
            array_map(fn ($m) => ['code' => $m['code'], 'size' => $m['size']], $this->service->pendingMunicipalities('SP')['pending'])
        );
    }

    public function testWithoutFileSizesTheBatchStillRunsInIbgeOrder(): void
    {
        $this->repository->method('importedCityCodes')->willReturn([]);
        $this->downloader->method('zipSizes')->willThrowException(new RuntimeException('IBGE is down'));

        $this->assertSame([3500105, 3500204, 3526902], array_column($this->service->pendingMunicipalities('SP')['pending'], 'code'));
    }

    public function testImportsAMunicipalityByCode(): void
    {
        $this->repository->expects($this->once())->method('replaceCityFromStaging')
            ->with($this->callback(fn (array $city) => $city === [
                'city_code' => 3526902, 'state' => 'SP', 'name' => 'Limeira', 'name_normalized' => 'limeira',
            ]))
            ->willReturn(['streets' => 10, 'addresses' => 100]);

        $this->assertSame(
            ['name' => 'Limeira', 'code' => 3526902, 'streets' => 10, 'addresses' => 100],
            $this->service->importMunicipality('SP', ['code' => 3526902, 'name' => 'Limeira'])
        );
    }

    public function testCleansUpStagingAndTheCsvEvenWhenTheMergeFails(): void
    {
        $this->repository->method('replaceCityFromStaging')->willThrowException(new RuntimeException('Deadlock'));
        $this->repository->expects($this->exactly(2))->method('clearStaging')->with(3526902);   // before and after
        $this->downloader->expects($this->once())->method('discardCsv')->with('/tmp/3526902.csv');

        $this->expectException(RuntimeException::class);

        $this->service->importMunicipality('SP', ['code' => 3526902, 'name' => 'Limeira']);
    }
}
