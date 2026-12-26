<?php

namespace App\Tests\Service;

use App\Service\System\FrontendStatus;
use App\Service\System\SystemdUnitClassifier;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class FrontendStatusTest extends TestCase
{
    public function testConfiguredButMissingUnitRemainsInFrontStatus(): void
    {
        $directory = sys_get_temp_dir().'/remotelabz-frontend-status-'.uniqid('', true);
        $unitDirectory = $directory.'/units';
        $binaryDirectory = $directory.'/bin';
        mkdir($unitDirectory, 0777, true);
        mkdir($binaryDirectory, 0777, true);
        $unitName = 'remotelabz-expected.service';
        file_put_contents($unitDirectory.'/'.$unitName, "[Service]\nType=simple\n");

        $systemctl = $binaryDirectory.'/systemctl';
        file_put_contents($systemctl, <<<'SH'
#!/bin/sh
printf '%s\n' \
    'LoadState=not-found' \
    'Description=Unit not found' \
    'ActiveState=inactive' \
    'SubState=dead' \
    'UnitFileState=not-found' \
    'MainPID=0'
SH
        );
        chmod($systemctl, 0755);

        $previousPath = getenv('PATH');
        putenv('PATH='.$binaryDirectory.':'.$previousPath);

        try {
            $frontendStatus = new FrontendStatus(
                new NullLogger(),
                new SystemdUnitClassifier($unitDirectory)
            );

            $status = $frontendStatus->getStatus();
            $unit = array_values(array_filter(
                $status['services'],
                static fn (array $service): bool => $unitName === $service['name']
            ));

            $this->assertCount(1, $unit);
            $this->assertTrue($unit[0]['missing']);
            $this->assertSame('not-found', $unit[0]['unit_file_state']);
            $this->assertTrue($status['has_error']);
        } finally {
            putenv('PATH='.$previousPath);
            unlink($systemctl);
            unlink($unitDirectory.'/'.$unitName);
            rmdir($binaryDirectory);
            rmdir($unitDirectory);
            rmdir($directory);
        }
    }
}
