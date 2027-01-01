<?php

namespace Tests\Feature;

use App\Services\ArchiveExtractor;
use Illuminate\Support\Facades\File;
use PharData;
use Tests\TestCase;

class ArchiveExtractorTest extends TestCase
{
    private string $workDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workDir = sys_get_temp_dir().'/mcwc-extractor-'.uniqid();
        File::ensureDirectoryExists($this->workDir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->workDir);
        parent::tearDown();
    }

    public function test_extracts_tar_gz_with_long_names(): void
    {
        $longDir = 'mundo/'.str_repeat('carpeta-muy-larga/', 8);
        $source = $this->workDir.'/source';
        File::ensureDirectoryExists($source.'/'.$longDir);
        File::put($source.'/mundo/level.dat', 'fake-level');
        File::put($source.'/'.$longDir.'region.mca', str_repeat('x', 100000));

        $tarPath = $this->workDir.'/mundo.tar';
        $phar = new PharData($tarPath);
        $phar->buildFromDirectory($source);
        $phar->compress(\Phar::GZ);
        unset($phar);
        File::delete($tarPath);

        $destination = $this->workDir.'/out';
        (new ArchiveExtractor)->extract($tarPath.'.gz', 'tar.gz', $destination);

        $this->assertSame('fake-level', File::get($destination.'/mundo/level.dat'));
        $this->assertSame(100000, File::size($destination.'/'.$longDir.'region.mca'));
    }

    public function test_tar_traversal_and_links_are_skipped(): void
    {
        $tarPath = $this->workDir.'/malo.tar';
        $tar = fopen($tarPath, 'wb');
        $this->writeTarEntry($tar, '../fuera.txt', '0', 'malo');
        $this->writeTarEntry($tar, 'mundo/enlace', '2', '');
        $this->writeTarEntry($tar, 'mundo/level.dat', '0', 'fake-level');
        fwrite($tar, str_repeat("\0", 1024));
        fclose($tar);

        $destination = $this->workDir.'/out';
        (new ArchiveExtractor)->extract($tarPath, 'tar', $destination);

        $this->assertFileDoesNotExist($this->workDir.'/fuera.txt');
        $this->assertFileDoesNotExist($destination.'/mundo/enlace');
        $this->assertSame('fake-level', File::get($destination.'/mundo/level.dat'));
    }

    /**
     * @param  resource  $tar
     */
    private function writeTarEntry($tar, string $name, string $type, string $contents): void
    {
        $header = str_pad($name, 100, "\0")
            .str_pad('0000644', 8, "\0", STR_PAD_LEFT)
            .str_pad('0000000', 8, "\0", STR_PAD_LEFT)
            .str_pad('0000000', 8, "\0", STR_PAD_LEFT)
            .str_pad(decoct(strlen($contents)), 11, '0', STR_PAD_LEFT)."\0"
            .str_pad(decoct(time()), 11, '0', STR_PAD_LEFT)."\0"
            .str_repeat(' ', 8)
            .$type
            .str_repeat("\0", 100)
            ."ustar\0".'00'
            .str_repeat("\0", 247);
        $header = substr_replace($header, str_pad(decoct(array_sum(array_map('ord', str_split($header)))), 6, '0', STR_PAD_LEFT)."\0 ", 148, 8);

        fwrite($tar, $header);
        fwrite($tar, $contents);
        $padding = (512 - strlen($contents) % 512) % 512;
        fwrite($tar, str_repeat("\0", $padding));
    }
}
