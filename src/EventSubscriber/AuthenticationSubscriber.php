<?php

namespace App\EventSubscriber;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Psr\Log\LoggerInterface;

class AuthenticationSubscriber implements EventSubscriberInterface
{
    /**
     * Nombre maximum de tentatives avant blocage
     */
    private const MAX_ATTEMPTS = 5;

    /**
     * Durée du blocage en minutes
     */
    private const LOCK_DURATION = 15;

    /**
     * Durée après laquelle les tentatives échouées sont réinitialisées (en minutes)
     */
    private const RESET_DURATION = 30;

    private EntityManagerInterface $entityManager;
    private UserRepository $userRepository;
    private ?LoggerInterface $logger;

    public function __construct(
        EntityManagerInterface $entityManager,
        UserRepository $userRepository,
        ?LoggerInterface $logger = null
    ) {
        $this->entityManager = $entityManager;
        $this->userRepository = $userRepository;
        $this->logger = $logger;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            LoginFailureEvent::class => 'onLoginFailure',
            LoginSuccessEvent::class => 'onLoginSuccess',
        ];
    }

    /**
     * Gère les échecs de connexion
     */
    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $request = $event->getRequest();
        $content = json_decode($request->getContent(), true);
        $email = $content['email'] ?? $content['username'] ?? null;

        if ($email === null) {
            return;
        }

        $user = $this->userRepository->findOneBy(['email' => $email]);

        if ($user === null) {
            // Log la tentative avec un email inexistant (possible énumération)
            $this->logSecurityEvent('login_failed_unknown_user', [
                'email' => $email,
                'ip' => $request->getClientIp(),
            ]);
            return;
        }

        // Vérifier si les anciennes tentatives doivent être réinitialisées
        $lastFailedLogin = $user->getLastFailedLogin();
        if ($lastFailedLogin !== null) {
            $resetTime = (clone $lastFailedLogin)->modify('+' . self::RESET_DURATION . ' minutes');
            if (new \DateTime() > $resetTime) {
                $user->resetFailedLoginAttempts();
            }
        }

        // Incrémenter le compteur de tentatives échouées
        $user->incrementFailedLoginAttempts();

        // Log la tentative échouée
        $this->logSecurityEvent('login_failed', [
            'email' => $email,
            'ip' => $request->getClientIp(),
            'attempts' => $user->getFailedLoginAttempts(),
        ]);

        // Vérifier si le compte doit être bloqué
        if ($user->getFailedLoginAttempts() >= self::MAX_ATTEMPTS) {
            $user->lockAccount(self::LOCK_DURATION);

            $this->logSecurityEvent('account_locked', [
                'email' => $email,
                'ip' => $request->getClientIp(),
                'locked_until' => $user->getLockedUntil()->format('Y-m-d H:i:s'),
            ]);
        }

        $this->entityManager->persist($user);
        $this->entityManager->flush();
    }

    /**
     * Gère les connexions réussies
     */
    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();

        if (!$user instanceof User) {
            return;
        }

        // Réinitialiser les tentatives échouées
        $user->resetFailedLoginAttempts();
        $user->setLastSuccessfulLogin(new \DateTime());

        $this->logSecurityEvent('login_success', [
            'email' => $user->getEmail(),
            'ip' => $event->getRequest()->getClientIp(),
        ]);

        $this->entityManager->persist($user);
        $this->entityManager->flush();
    }

    /**
     * Log les événements de sécurité
     */
    private function logSecurityEvent(string $type, array $context): void
    {
        if ($this->logger === null) {
            return;
        }

        $message = sprintf('[SECURITY] %s', $type);

        switch ($type) {
            case 'login_failed':
            case 'login_failed_unknown_user':
                $this->logger->warning($message, $context);
                break;
            case 'account_locked':
                $this->logger->error($message, $context);
                break;
            case 'login_success':
                $this->logger->info($message, $context);
                break;
            default:
                $this->logger->debug($message, $context);
        }
    }
}
