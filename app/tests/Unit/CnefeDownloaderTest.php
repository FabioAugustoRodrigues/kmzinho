<?php

namespace app\tests\Unit;

use app\domain\geo\AddressNormalizer;
use app\domain\geo\CnefeDownloader;
use app\domain\geo\HttpClient;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZipArchive;

class CnefeDownloaderTest extends TestCase
{
    private const LOCALITIES = 'https://ibge.test/localidades';
    private const CNEFE = 'https://ibge.test/cnefe';

    private HttpClient&MockObject $http;
    private string $dataDir;

    protected function setUp(): void
    {
        $this->http = $this->createMock(HttpClient::class);
        $this->dataDir = sys_get_temp_dir() . '/cnefe-test-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob("{$this->dataDir}/*/*") ?: [] as $file) {
            unlink($file);
        }
        foreach (glob("{$this->dataDir}/*") ?: [] as $dir) {
            rmdir($dir);
        }
        @rmdir($this->dataDir);
    }

    public function testListsMunicipalitiesOfAState(): void
    {
        $this->http->expects($this->once())->method('getJson')
            ->with(self::LOCALITIES . '/estados/SP/municipios')
            ->willReturn([['id' => 3526902, 'nome' => 'Limeira'], ['id' => 3509502, 'nome' => 'Campinas']]);

        $this->assertSame(
            [['code' => 3526902, 'name' => 'Limeira'], ['code' => 3509502, 'name' => 'Campinas']],
            $this->downloader()->listMunicipalities('sp')
        );
    }

    public function testFindsAMunicipalityIgnoringAccentsAndCase(): void
    {
        $this->http->method('getJson')->willReturn([['id' => 3550308, 'nome' => 'São Paulo']]);

        $this->assertSame(['code' => 3550308, 'name' => 'São Paulo'], $this->downloader()->findMunicipality('SP', 'sao paulo'));
    }

    public function testFailsWhenIbgeDoesNotAnswer(): void
    {
        $this->http->method('getJson')->willReturn(null);

        $this->expectException(RuntimeException::class);

        $this->downloader()->listMunicipalities('SP');
    }

    public function testDownloadsUnderAPartNameAndKeepsOnlyACompleteZip(): void
    {
        $this->http->method('getText')->willReturn('<a href="3526902_LIMEIRA.zip">');
        $this->http->expects($this->once())->method('download')
            ->willReturnCallback(function (string $url, string $path) {
                $this->assertSame(self::CNEFE . '/35_SP/3526902_LIMEIRA.zip', $url);
                $this->assertStringEndsWith('.part', $path);
                $this->writeZip($path, "header\nrow\n");

                return true;
            });

        $csv = $this->downloader()->fetchCsv('SP', 3526902);

        $this->assertSame("header\nrow\n", file_get_contents($csv));
        $this->assertFileExists("{$this->dataDir}/3526902/cnefe.zip");
        $this->assertFileDoesNotExist("{$this->dataDir}/3526902/cnefe.zip.part");
    }

    public function testRemovesAnInvalidZipSoTheNextRunDownloadsItAgain(): void
    {
        mkdir("{$this->dataDir}/3526902", 0775, true);
        file_put_contents("{$this->dataDir}/3526902/cnefe.zip", 'cut short');
        $this->http->expects($this->never())->method('download');

        try {
            $this->downloader()->fetchCsv('SP', 3526902);
            $this->fail('An invalid zip must not be accepted.');
        } catch (RuntimeException) {
        }

        $this->assertFileDoesNotExist("{$this->dataDir}/3526902/cnefe.zip");
    }

    public function testExtractsAgainOverAStaleCsv(): void
    {
        mkdir("{$this->dataDir}/3526902", 0775, true);
        $this->writeZip("{$this->dataDir}/3526902/cnefe.zip", "full file\n");
        file_put_contents("{$this->dataDir}/3526902/3526902_LIMEIRA.csv", 'half');

        $csv = $this->downloader()->fetchCsv('SP', 3526902);

        $this->assertSame("full file\n", file_get_contents($csv));
    }

    private function downloader(): CnefeDownloader
    {
        return new CnefeDownloader($this->http, new AddressNormalizer(), self::LOCALITIES, self::CNEFE, $this->dataDir);
    }

    private function writeZip(string $path, string $csv): void
    {
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('3526902_LIMEIRA.csv', $csv);
        $zip->close();
    }
}
