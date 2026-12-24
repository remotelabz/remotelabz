<?php

namespace App\Service\Monitor;

use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;

class MessengerConnectionMonitor
{
    public function __construct(
        private readonly MessageCountAwareInterface $frontTransport
    ) {
    }

    /**
     * @return array{connected: bool, error: string|null, checked_at: \DateTimeImmutable}
     */
    public function getStatus(): array
    {
        try {
            $this->frontTransport->getMessageCount();

            return [
                'connected' => true,
                'error' => null,
                'checked_at' => new \DateTimeImmutable(),
            ];
        } catch (TransportException|\AMQPException $exception) {
            return [
                'connected' => false,
                'error' => $this->getSafeErrorMessage($exception),
                'checked_at' => new \DateTimeImmutable(),
            ];
        }
    }

    private function getSafeErrorMessage(\Throwable $exception): string
    {
        $reason = $exception->getMessage();
        for ($cause = $exception->getPrevious(); null !== $cause; $cause = $cause->getPrevious()) {
            if ('' !== trim($cause->getMessage())) {
                $reason = $cause->getMessage();
            }
        }

        if (preg_match('/ACCESS_REFUSED|login was refused|authentication failure/i', $reason)) {
            return 'RabbitMQ a refusé l’authentification ou l’accès au vhost. Vérifiez les identifiants et les permissions du compte.';
        }

        $reason = preg_replace('~(amqps?://)[^/@\s]+@~i', '$1[credentials]@', $reason) ?? $reason;
        $reason = preg_replace('/\b(password|passwd|secret|token)\b(\s*[:=]\s*)[^\s,;]+/i', '$1$2[redacted]', $reason) ?? $reason;

        return mb_substr($reason, 0, 500);
    }
}
