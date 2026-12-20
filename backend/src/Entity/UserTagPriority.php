<?php

namespace App\Entity;

use App\Repository\UserTagPriorityRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A per-user routing priority for a tag (e.g. "stairs" => "avoid"). One row
 * per user and tag; a neutral priority is not stored at all unless the user
 * picked a value for an aspect preference (see $value), which survives a
 * neutral level so switching back keeps the choice.
 */
#[ORM\Entity(repositoryClass: UserTagPriorityRepository::class)]
#[ORM\Table(name: 'user_tag_priorities')]
#[ORM\UniqueConstraint(name: 'uq_user_tag_priorities_user_tag', columns: ['user_id', 'tag'])]
class UserTagPriority
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
        private readonly User $user,

        #[ORM\Column(length: 50)]
        private readonly string $tag,

        #[ORM\Column(length: 20)]
        private string $priority,

        #[ORM\Column(length: 255, nullable: true)]
        private ?string $value = null,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getTag(): string
    {
        return $this->tag;
    }

    public function getPriority(): string
    {
        return $this->priority;
    }

    public function setPriority(string $priority): void
    {
        $this->priority = $priority;
    }

    /** The aspect value the user picked for the tag, e.g. ">100"; null for tags without selectable values. */
    public function getValue(): ?string
    {
        return $this->value;
    }

    public function setValue(?string $value): void
    {
        $this->value = $value;
    }
}
