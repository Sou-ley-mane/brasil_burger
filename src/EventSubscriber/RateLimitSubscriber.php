<?php

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;

class RateLimitSubscriber implements EventSubscriberInterface
{
    private ?RateLimiterFactory $loginLimiter;
    private ?RateLimiterFactory $registrationLimiter;
    private ?RateLimiterFactory $apiLimiter;

    public function __construct(
        ?RateLimiterFactory $loginLimiter = null,
        ?RateLimiterFactory $registrationLimiter = null,
        ?RateLimiterFactory $apiLimiter = null
    ) {
        $this->loginLimiter = $loginLimiter;
        $this->registrationLimiter = $registrationLimiter;
        $this->apiLimiter = $apiLimiter;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 10],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $path = $request->getPathInfo();
        $method = $request->getMethod();
        $clientIp = $request->getClientIp() ?? 'unknown';

        // Rate limiting pour le login
        if ($path === '/api/login' && $method === 'POST') {
            $this->checkRateLimit($this->loginLimiter, $clientIp, 'login');
            return;
        }

        // Rate limiting pour l'inscription
        if (in_array($path, ['/api/register', '/api/clients']) && $method === 'POST') {
            $this->checkRateLimit($this->registrationLimiter, $clientIp, 'registration');
            return;
        }

        // Rate limiting général pour l'API
        if (str_starts_with($path, '/api/')) {
            $this->checkRateLimit($this->apiLimiter, $clientIp, 'api');
        }
    }

    private function checkRateLimit(?RateLimiterFactory $limiterFactory, string $key, string $type): void
    {
        if ($limiterFactory === null) {
            return;
        }

        $limiter = $limiterFactory->create($key);
        $limit = $limiter->consume(1);

        if (!$limit->isAccepted()) {
            $retryAfter = $limit->getRetryAfter();
            $waitTime = $retryAfter ? $retryAfter->getTimestamp() - time() : 60;

            $messages = [
                'login' => 'Trop de tentatives de connexion. Veuillez réessayer dans %d seconde(s).',
                'registration' => 'Trop de demandes d\'inscription. Veuillez réessayer dans %d seconde(s).',
                'api' => 'Limite de requêtes atteinte. Veuillez réessayer dans %d seconde(s).',
            ];

            $message = sprintf($messages[$type] ?? $messages['api'], $waitTime);

            throw new TooManyRequestsHttpException($waitTime, $message);
        }
    }
}
