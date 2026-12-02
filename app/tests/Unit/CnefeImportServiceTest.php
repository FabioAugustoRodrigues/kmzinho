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
 * The batch loop of importState(): what is skipped, retried and reported.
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

    /** @var int[] city codes passed to replaceCityFromStaging() */
    private array $imported = [];

    protected function setUp(): void
    {
        $this->downloader = $this->createMock(CnefeDownloader::class);
        $this->downloader->method('listMunicipalities')->willReturn(self::MUNICIPALITIES);
        $this->downloader->method('fetchCsv')->willReturnCallback(fn (string $state, int $code) => "/tmp/{$code}.csv");

        $reader = $this->createMock(CnefeCsvReader::class);
        $reader->method('rows')->willReturnCallback(fn () => yield from []);

        $this->repository = $this->createMock(CnefeRepository::class);
        $this->repository->method('replaceCityFromStaging')->willReturnCallback(function (array $city) {
            $this->imported[] = $city['city_code'];

            return ['streets' => 10, 'addresses' => 100];
        });

        $this->service = new CnefeImportService($this->downloader, $reader, $this->repository, new AddressNormalizer());
    }

    public function testImportsEveryMunicipalityOfTheState(): void
    {
        $this->repository->method('importedCityCodes')->willReturn([]);

        $summary = $this->service->importState('sp');

        $this->assertSame(['imported' => 3, 'skipped' => 0, 'failed' => []], $summary);
        $this->assertSame([3500105, 3500204, 3526902], $this->imported);
    }

    public function testSkipsCitiesAlreadyImportedSoARunCanResume(): void
    {
        $this->repository->method('importedCityCodes')->willReturn([3500105, 3526902]);

        $summary = $this->service->importState('SP');

        $this->assertSame(2, $summary['skipped']);
        $this->assertSame([3500204], $this->imported);
    }

    public function testForceImportsAgainCitiesAlreadyImported(): void
    {
        $this->repository->expects($this->never())->method('importedCityCodes');

        $this->service->importState('SP', force: true);

        $this->assertSame([3500105, 3500204, 3526902], $this->imported);
    }

    public function testGoesOnPastAFailingCity(): void
    {
        $this->repository->method('importedCityCodes')->willReturn([]);
        $downloader = $this->createMock(CnefeDownloader::class);
        $downloader->method('listMunicipalities')->willReturn(self::MUNICIPALITIES);
        $downloader->method('fetchCsv')->willReturnCallback(function (string $state, int $code) {
            if ($code === 3500204) {
                throw new RuntimeException('Download failed');
            }

            return "/tmp/{$code}.csv";
        });
        $reader = $this->createMock(CnefeCsvReader::class);
        $reader->method('rows')->willReturnCallback(fn () => yield from []);
        $service = new CnefeImportService($downloader, $reader, $this->repository, new AddressNormalizer());

        $summary = $service->importState('SP');

        $this->assertSame(2, $summary['imported']);
        $this->assertSame([['code' => 3500204, 'name' => 'Adolfo', 'error' => 'Download failed']], $summary['failed']);
        $this->assertSame([3500105, 3526902], $this->imported);
    }

    public function testReportsEachCity(): void
    {
        $this->repository->method('importedCityCodes')->willReturn([3500105]);
        $events = [];

        $this->service->importState('SP', onCity: function (array $event) use (&$events) {
            $events[] = $event;
        });

        $this->assertSame(['skipped', 'imported', 'imported'], array_column($events, 'status'));
        $this->assertSame([1, 2, 3], array_column($events, 'position'));
        $this->assertSame([3, 3, 3], array_column($events, 'total'));
        $this->assertSame(['name' => 'Limeira', 'streets' => 10, 'addresses' => 100], [
            'name' => $events[2]['name'], 'streets' => $events[2]['streets'], 'addresses' => $events[2]['addresses'],
        ]);
    }

    public function testCleansUpStagingAndTheCsvEvenWhenTheMergeFails(): void
    {
        $this->repository->method('importedCityCodes')->willReturn([]);
        $repository = $this->createMock(CnefeRepository::class);
        $repository->method('replaceCityFromStaging')->willThrowException(new RuntimeException('Deadlock'));
        $repository->expects($this->exactly(6))->method('clearStaging');   // before and after, 3 cities
        $this->downloader->expects($this->exactly(3))->method('discardCsv');
        $reader = $this->createMock(CnefeCsvReader::class);
        $reader->method('rows')->willReturnCallback(fn () => yield from []);
        $service = new CnefeImportService($this->downloader, $reader, $repository, new AddressNormalizer());

        $summary = $service->importState('SP');

        $this->assertCount(3, $summary['failed']);
    }
}
