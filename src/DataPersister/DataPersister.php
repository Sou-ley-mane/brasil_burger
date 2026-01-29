<?php

namespace App\DataPersister;

use App\Entity\User;
use App\Entity\Livreur;
use App\Entity\Gestionnaire;
use App\Entity\Client;
use Doctrine\ORM\EntityManagerInterface;
use ApiPlatform\Core\DataPersister\DataPersisterInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class DataPersister implements DataPersisterInterface
{
    private UserPasswordHasherInterface $passwordHasher;
    private EntityManagerInterface $entityManager;
    private ?TokenInterface $token;

    /**
     * Nombre maximum de tentatives de connexion avant blocage
     */
    private const MAX_LOGIN_ATTEMPTS = 5;

    /**
     * Durée du blocage en minutes
     */
    private const LOCK_DURATION_MINUTES = 15;

    public function __construct(
        UserPasswordHasherInterface $passwordHasher,
        EntityManagerInterface $entityManager,
        TokenStorageInterface $tokenStorage
    ) {
        $this->passwordHasher = $passwordHasher;
        $this->entityManager = $entityManager;
        $this->token = $tokenStorage->getToken();
    }

    public function supports($data): bool
    {
        return $data instanceof User;
    }

    /**
     * @param User $data
     */
    public function persist($data)
    {
        // Vérifier si un mot de passe en clair a été fourni
        $plainPassword = $data->getPlainPassword();

        if ($plainPassword !== null) {
            // Valider la complexité du mot de passe
            $this->validatePasswordStrength($plainPassword);

            // Hacher le mot de passe
            $hashedPassword = $this->passwordHasher->hashPassword($data, $plainPassword);
            $data->setPassword($hashedPassword);

            // Effacer le mot de passe en clair pour la sécurité
            $data->eraseCredentials();
        } elseif ($data->getId() === null) {
            // Nouveau utilisateur sans mot de passe fourni
            throw new BadRequestHttpException("Le mot de passe est obligatoire pour créer un compte.");
        }

        // Configuration spécifique par type d'utilisateur
        if ($data instanceof Livreur) {
            $data->setMatricule("Moto-" . date("His") . "-DK");
            $data->setRoles(["ROLE_LIVREUR"]);
            $data->setEtat("disponible");
            if ($this->token !== null && $this->token->getUser() instanceof Gestionnaire) {
                $data->setGestionnaire($this->token->getUser());
            }
        } elseif ($data instanceof Gestionnaire) {
            $data->setEtat("actif");
            $data->setRoles(["ROLE_GESTIONNAIRE"]);
        } elseif ($data instanceof Client) {
            $data->setEtat("true");
            $data->setRoles(["ROLE_CLIENT"]);
        }

        // Initialiser les compteurs de sécurité pour les nouveaux utilisateurs
        if ($data->getId() === null) {
            $data->setFailedLoginAttempts(0);
            $data->setLockedUntil(null);
        }

        $this->entityManager->persist($data);
        $this->entityManager->flush();
    }

    /**
     * Valide la force du mot de passe
     */
    private function validatePasswordStrength(string $password): void
    {
        $errors = [];

        if (strlen($password) < 8) {
            $errors[] = "Le mot de passe doit contenir au moins 8 caractères.";
        }

        if (strlen($password) > 64) {
            $errors[] = "Le mot de passe ne peut pas dépasser 64 caractères.";
        }

        if (!preg_match('/[a-z]/', $password)) {
            $errors[] = "Le mot de passe doit contenir au moins une lettre minuscule.";
        }

        if (!preg_match('/[A-Z]/', $password)) {
            $errors[] = "Le mot de passe doit contenir au moins une lettre majuscule.";
        }

        if (!preg_match('/\d/', $password)) {
            $errors[] = "Le mot de passe doit contenir au moins un chiffre.";
        }

        if (!preg_match('/[@$!%*?&#\-_]/', $password)) {
            $errors[] = "Le mot de passe doit contenir au moins un caractère spécial (@$!%*?&#-_).";
        }

        // Vérifier les mots de passe courants
        $commonPasswords = ['password', '12345678', 'qwerty123', 'admin123', 'letmein1'];
        if (in_array(strtolower($password), $commonPasswords)) {
            $errors[] = "Ce mot de passe est trop commun, veuillez en choisir un autre.";
        }

        if (!empty($errors)) {
            throw new BadRequestHttpException(implode(" ", $errors));
        }
    }

    public function remove($data)
    {
        if ($data instanceof Gestionnaire) {
            $etatGestionnaire = $data->getEtat();
            if ($etatGestionnaire === "non_actif") {
                throw new BadRequestHttpException("Ce gestionnaire est déjà supprimé.");
            }
            $data->setEtat("non_actif");
            $this->entityManager->persist($data);
            $this->entityManager->flush();
        } elseif ($data instanceof Client) {
            $etatClient = $data->getEtat();
            if ($etatClient === "false") {
                throw new BadRequestHttpException("Ce client est déjà supprimé.");
            }
            $data->setEtat("false");
            $this->entityManager->persist($data);
            $this->entityManager->flush();
        } elseif ($data instanceof Livreur) {
            $etatLivreur = $data->getEtat();
            if ($etatLivreur === "inactif") {
                throw new BadRequestHttpException("Ce livreur est déjà supprimé.");
            }
            $data->setEtat("inactif");
            $this->entityManager->persist($data);
            $this->entityManager->flush();
        }
    }
}
