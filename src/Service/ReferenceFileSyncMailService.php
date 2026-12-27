<?php

namespace App\Service;

use App\Repository\UserRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * Envoie une alerte e-mail aux administrateurs lorsqu'un run nocturne de
 * synchronisation des fichiers de référence se termine en avertissement ou en
 * erreur.
 */
class ReferenceFileSyncMailService
{
    private MailerInterface $mailer;
    private \Twig\Environment $twig;
    private UserRepository $userRepository;
    private LoggerInterface $logger;
    private string $contactMail;
    private string $mailSubject;

    public function __construct(
        MailerInterface $mailer,
        \Twig\Environment $twig,
        UserRepository $userRepository,
        LoggerInterface $logger,
        string $contactMail,
        string $mailSubject
    ) {
        $this->mailer = $mailer;
        $this->twig = $twig;
        $this->userRepository = $userRepository;
        $this->logger = $logger;
        $this->contactMail = $contactMail;
        $this->mailSubject = $mailSubject;
    }

    /**
     * @param array<string, mixed> $run entrée de journal (statut, résumé, erreur…)
     */
    public function sendRunFailureNotification(array $run): void
    {
        $status = (string) ($run['status'] ?? ReferenceFileSyncState::STATUS_ERROR);
        if (!in_array($status, [ReferenceFileSyncState::STATUS_WARNING, ReferenceFileSyncState::STATUS_ERROR], true)) {
            return;
        }

        if ('' === trim($this->contactMail)) {
            $this->logger->warning('[ReferenceFileSyncMailService]::No CONTACT_MAIL configured, no sync alert sent');

            return;
        }

        $recipients = $this->getAdministratorEmails();
        if (empty($recipients)) {
            $recipients = [$this->contactMail];
        }

        $statusLabel = ReferenceFileSyncState::STATUS_WARNING === $status ? 'warning' : 'failure';
        $attemptDate = (string) ($run['attempt_date'] ?? 'unknown date');

        $email = (new Email())
            ->from($this->contactMail)
            ->to(...$recipients)
            ->subject(sprintf(
                '%s — Reference files sync %s (%s UTC)',
                $this->mailSubject,
                $statusLabel,
                $attemptDate
            ))
            ->html($this->twig->render('emails/reference_files_sync_failed.html.twig', [
                'run' => $run,
                'status' => $status,
                'statusLabel' => $statusLabel,
                'summary' => is_array($run['summary'] ?? null) ? $run['summary'] : [],
                'adminPath' => '/admin/reference-files',
            ]));

        try {
            $this->mailer->send($email);
            $this->logger->info('[ReferenceFileSyncMailService]::Sync alert sent', [
                'status' => $status,
                'recipients' => $recipients,
                'attempt_date' => $attemptDate,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('[ReferenceFileSyncMailService]::Failed to send sync alert: '.$e->getMessage());
        }
    }

    /**
     * @return string[]
     */
    private function getAdministratorEmails(): array
    {
        $emails = [];
        try {
            foreach ($this->userRepository->findByRole('%ADMIN%') as $user) {
                if (!$user->isAdministrator()) {
                    continue;
                }
                $email = $user->getEmail();
                if ($email && filter_var($email, \FILTER_VALIDATE_EMAIL) && !in_array($email, $emails, true)) {
                    $emails[] = $email;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[ReferenceFileSyncMailService]::Unable to resolve administrator emails: '.$e->getMessage());
        }

        return $emails;
    }
}
