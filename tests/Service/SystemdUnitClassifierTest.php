<?php

namespace App\Tests\Service;

use App\Service\System\SystemdUnitClassifier;
use PHPUnit\Framework\TestCase;

class SystemdUnitClassifierTest extends TestCase
{
    public function testMissingExpectedUnitIsUnhealthyAndCountedAsNotRunning(): void
    {
        $unitDirectory = sys_get_temp_dir().'/remotelabz-systemd-missing-test-'.uniqid('', true);
        mkdir($unitDirectory);
        $unitName = 'remotelabz-missing.service';
        file_put_contents($unitDirectory.'/'.$unitName, "[Service]\nType=simple\n");

        try {
            $classifier = new SystemdUnitClassifier($unitDirectory);
            $service = $classifier->classify([
                'name' => $unitName,
                'load_state' => 'not-found',
                'active_state' => 'inactive',
                'sub_state' => 'dead',
                'is_running' => false,
            ]);
            $summary = $classifier->summarize([$service]);

            $this->assertTrue($service['missing']);
            $this->assertFalse($service['ok']);
            $this->assertSame(['total' => 1, 'running' => 0, 'has_error' => true], $summary);
        } finally {
            unlink($unitDirectory.'/'.$unitName);
            rmdir($unitDirectory);
        }
    }

    public function testDiscoversEverySupportedUnitTypeFromConfiguredDirectory(): void
    {
        $unitDirectory = sys_get_temp_dir().'/remotelabz-systemd-test-'.uniqid('', true);
        mkdir($unitDirectory);

        try {
            foreach ([
                'remotelabz-app.service',
                'remotelabz-app.timer',
                'remotelabz-app.slice',
                'remotelabz-app.target',
                'README.md',
            ] as $filename) {
                file_put_contents($unitDirectory.'/'.$filename, '');
            }

            $classifier = new SystemdUnitClassifier($unitDirectory);

            $this->assertSame([
                'remotelabz-app.service',
                'remotelabz-app.slice',
                'remotelabz-app.target',
                'remotelabz-app.timer',
            ], $classifier->discoverUnits());
        } finally {
            foreach (glob($unitDirectory.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($unitDirectory);
        }
    }
}
