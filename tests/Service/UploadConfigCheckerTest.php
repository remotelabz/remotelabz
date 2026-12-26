<?php

namespace App\Tests\Service;

use App\Service\UploadConfigChecker;
use PHPUnit\Framework\TestCase;

class UploadConfigCheckerTest extends TestCase
{
    private string $imageDir;
    private string $isoDir;

    protected function setUp(): void
    {
        $this->imageDir = sys_get_temp_dir().'/upcheck-img-'.uniqid('', true);
        $this->isoDir = sys_get_temp_dir().'/upcheck-iso-'.uniqid('', true);
        mkdir($this->imageDir, 0777, true);
        mkdir($this->isoDir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach ([$this->imageDir, $this->isoDir] as $dir) {
            if (is_dir($dir)) {
                @rmdir($dir);
            }
        }
    }

    /**
     * @param array<string, string> $ini
     */
    private function checker(array $ini, ?string $tmpDir = null): UploadConfigChecker
    {
        return new class($this->imageDir, $this->isoDir, $ini, $tmpDir) extends UploadConfigChecker {
            /** @var array<string, string> */
            private array $ini;
            private ?string $tmpDir;

            public function __construct(string $image, string $iso, array $ini, ?string $tmpDir)
            {
                parent::__construct($image, $iso);
                $this->ini = $ini;
                $this->tmpDir = $tmpDir;
            }

            protected function getIni(string $key): string
            {
                if ('upload_tmp_dir' === $key && null !== $this->tmpDir) {
                    return $this->tmpDir;
                }

                return $this->ini[$key] ?? '';
            }
        };
    }

    public function testHealthyConfigurationIsOk(): void
    {
        $tmpDir = $this->imageDir; // dir existant, writable, espace disque
        $checker = $this->checker([
            'upload_max_filesize' => '20G',
            'post_max_size' => '21G',
            'max_input_time' => '-1',
            'max_execution_time' => '3600',
        ], $tmpDir);

        $report = $checker->check();

        $this->assertSame(UploadConfigChecker::STATUS_OK, $report['status']);
        $this->assertSame([], $report['issues']);
        $this->assertGreaterThan(0, $report['limits']['effective_max_bytes']);
    }

    public function testTinyUploadLimitIsAnError(): void
    {
        $checker = $this->checker([
            'upload_max_filesize' => '2M',
            'post_max_size' => '8M',
            'max_input_time' => '-1',
            'max_execution_time' => '3600',
        ]);

        $report = $checker->check();

        $this->assertSame(UploadConfigChecker::STATUS_ERROR, $report['status']);
        $this->assertContains('upload_max_filesize_too_small', $this->issueCodes($report));
    }

    public function testPostMaxBelowUploadMaxIsAnError(): void
    {
        $checker = $this->checker([
            'upload_max_filesize' => '20G',
            'post_max_size' => '8M',
            'max_input_time' => '-1',
            'max_execution_time' => '3600',
        ]);

        $report = $checker->check();

        $this->assertContains('post_max_size_below_upload_max', $this->issueCodes($report));
    }

    public function testZeroMaxInputTimeIsAnError(): void
    {
        $checker = $this->checker([
            'upload_max_filesize' => '20G',
            'post_max_size' => '21G',
            'max_input_time' => '0',
            'max_execution_time' => '3600',
        ]);

        $report = $checker->check();

        $this->assertContains('max_input_time_zero', $this->issueCodes($report));
    }

    public function testDefaultTmpDirIsAWarning(): void
    {
        // upload_tmp_dir vide => fallback sys_get_temp_dir() + warning "default"
        $checker = $this->checker([
            'upload_max_filesize' => '20G',
            'post_max_size' => '21G',
            'max_input_time' => '-1',
            'max_execution_time' => '3600',
            'upload_tmp_dir' => '',
        ]);

        $report = $checker->check();

        $this->assertContains('upload_tmp_dir_default', $this->issueCodes($report));
        $this->assertSame(UploadConfigChecker::STATUS_WARNING, $report['status']);
    }

    public function testMissingDestinationIsAnError(): void
    {
        $checker = $this->checker([
            'upload_max_filesize' => '20G',
            'post_max_size' => '21G',
            'max_input_time' => '-1',
            'max_execution_time' => '3600',
        ]);
        // On supprime le répertoire ISO pour simuler un répertoire manquant.
        @rmdir($this->isoDir);

        $report = $checker->check();

        $this->assertContains('upload_directory_missing', $this->issueCodes($report));
        $this->assertSame(UploadConfigChecker::STATUS_ERROR, $report['status']);
    }

    public function testToBytes(): void
    {
        $this->assertSame(0, UploadConfigChecker::toBytes(''));
        $this->assertSame(1024, UploadConfigChecker::toBytes('1K'));
        $this->assertSame(1048576, UploadConfigChecker::toBytes('1M'));
        $this->assertSame(1073741824, UploadConfigChecker::toBytes('1G'));
        $this->assertSame(104857600, UploadConfigChecker::toBytes('104857600'));
    }

    /**
     * @param array $report
     *
     * @return string[]
     */
    private function issueCodes(array $report): array
    {
        return array_map(fn ($i) => $i['code'], $report['issues']);
    }
}
