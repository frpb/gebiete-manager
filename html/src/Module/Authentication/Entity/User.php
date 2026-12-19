<?php

namespace App\Module\Authentication\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity]
#[ORM\Table(name: 'ausr_user')]
#[ORM\UniqueConstraint(name: 'uniq_ausr_user_email', fields: ['email'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'usr_usrid')]
    private ?int $id = null;

    #[ORM\Column(name: 'usr_email', length: 180)]
    private string $email;

    #[ORM\Column(name: 'usr_password')]
    private string $password;

    /** @var Collection<int, Role> */
    #[ORM\ManyToMany(targetEntity: Role::class)]
    #[ORM\JoinTable(name: 'ausr_user_role')]
    #[ORM\JoinColumn(name: 'usr_usrid', referencedColumnName: 'usr_usrid', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'rol_rolid', referencedColumnName: 'rol_rolid', onDelete: 'CASCADE')]
    private Collection $roles;

    /** Fehlgeschlagene Anmeldungen in Folge (siehe LoginAttemptSubscriber). */
    #[ORM\Column(name: 'usr_failed_logins', options: ['default' => 0])]
    private int $failedLogins = 0;

    /** Nach zu vielen Fehlversuchen bis zu diesem Zeitpunkt gesperrt (null = nicht gesperrt). */
    #[ORM\Column(name: 'usr_locked_until', nullable: true)]
    private ?\DateTimeImmutable $lockedUntil = null;

    public function __construct(string $email)
    {
        $this->email = mb_strtolower(trim($email));
        $this->roles = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $email): self
    {
        $this->email = mb_strtolower(trim($email));

        return $this;
    }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    public function getRoles(): array
    {
        $roles = array_map(static fn (Role $role): string => $role->getName(), $this->roles->toArray());
        $roles[] = 'ROLE_USER';

        return array_values(array_unique($roles));
    }

    public function addRole(Role $role): self
    {
        if (!$this->roles->contains($role)) {
            $this->roles->add($role);
        }

        return $this;
    }

    public function removeRole(Role $role): self
    {
        $this->roles->removeElement($role);

        return $this;
    }

    /**
     * @return list<Role>
     */
    public function getAssignedRoles(): array
    {
        return array_values($this->roles->toArray());
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(string $password): self
    {
        $this->password = $password;

        return $this;
    }

    public function eraseCredentials(): void
    {
    }

    public function getFailedLogins(): int
    {
        return $this->failedLogins;
    }

    public function getLockedUntil(): ?\DateTimeImmutable
    {
        return $this->lockedUntil;
    }

    public function isLocked(?\DateTimeImmutable $now = null): bool
    {
        return null !== $this->lockedUntil && $this->lockedUntil > ($now ?? new \DateTimeImmutable());
    }

    /**
     * Fehlversuch zählen; ab $maxAttempts wird das Konto für $lockFor gesperrt und der Zähler beginnt neu.
     *
     * @return bool true, wenn das Konto jetzt gesperrt wurde
     */
    public function registerFailedLogin(int $maxAttempts, \DateInterval $lockFor): bool
    {
        ++$this->failedLogins;
        if ($this->failedLogins < $maxAttempts) {
            return false;
        }
        $this->failedLogins = 0;
        $this->lockedUntil = (new \DateTimeImmutable())->add($lockFor);

        return true;
    }

    /** Nach erfolgreicher Anmeldung oder durch einen Admin: Zähler und Sperre zurücksetzen. */
    public function resetLoginLock(): void
    {
        $this->failedLogins = 0;
        $this->lockedUntil = null;
    }
}