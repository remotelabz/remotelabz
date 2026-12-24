<?php

namespace App\Tests\Service\Monitor;

use App\Service\Monitor\MessengerConnectionMonitor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;

class MessengerConnectionMonitorTest extends TestCase
{
    public function testReportsConnectionWhenFrontTransportCanQueryItsQueue(): void
    {
        $transport = $this->createMock(MessageCountAwareInterface::class);
        $transport->expects($this->once())->method('getMessageCount')->willReturn(0);

        $status = (new MessengerConnectionMonitor($transport))->getStatus();

        $this->assertTrue($status['connected']);
        $this->assertNull($status['error']);
        $this->assertInstanceOf(\DateTimeImmutable::class, $status['checked_at']);
    }

    public function testReportsAuthenticationRejectionWithoutExposingCredentials(): void
    {
        $transport = $this->createMock(MessageCountAwareInterface::class);
        $transport->method('getMessageCount')->willThrowException(new TransportException(
            'Transport connection failed',
            0,
            new \RuntimeException('ACCESS_REFUSED - Login was refused')
        ));

        $status = (new MessengerConnectionMonitor($transport))->getStatus();

        $this->assertFalse($status['connected']);
        $this->assertStringContainsString('refusé l’authentification', $status['error']);
        $this->assertStringNotContainsString('password', strtolower($status['error']));
    }

    public function testRedactsCredentialsFromOtherTransportErrors(): void
    {
        $transport = $this->createMock(MessageCountAwareInterface::class);
        $transport->method('getMessageCount')->willThrowException(new TransportException(
            'Transport connection failed',
            0,
            new \RuntimeException('Could not connect to amqp://service:secret@broker:5672/vhost; password=secret')
        ));

        $status = (new MessengerConnectionMonitor($transport))->getStatus();

        $this->assertFalse($status['connected']);
        $this->assertStringContainsString('amqp://[credentials]@broker:5672/vhost', $status['error']);
        $this->assertStringNotContainsString('secret', $status['error']);
    }
}
