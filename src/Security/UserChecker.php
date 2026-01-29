<?php

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

class UserChecker implements UserCheckerInterface
{
    /**
     * Vérifie l'utilisateur avant l'authentification
     */
    public function checkPreAuth(UserInterface $user): void
    {
        if (!$user instanceof User) {
            return;
        }

        // Vérifier si le compte est bloqué
        if ($user->isLocked()) {
            $lockedUntil = $user->getLockedUntil();
            $remainingMinutes = ceil(($lockedUntil->getTimestamp() - time()) / 60);

            throw new CustomUserMessageAccountStatusException(
                sprintf(
                    'Votre compte est temporairement bloqué suite à trop de tentatives de connexion échouées. Veuillez réessayer dans %d minute(s).',
                    $remainingMinutes
                )
            );
        }

        // Vérifier si le compte est désactivé
        $etat = $user->getEtat();
        if (in_array($etat, ['non_actif', 'false', 'inactif'], true)) {
            throw new CustomUserMessageAccountStatusException(
                'Votre compte a été désactivé. Veuillez contacter l\'administrateur.'
            );
        }
    }

    /**
     * Vérifie l'utilisateur après l'authentification
     */
    public function checkPostAuth(UserInterface $user): void
    {
        if (!$user instanceof User) {
            return;
        }

        // Vérifications supplémentaires après authentification si nécessaire
    }
}
