<?php

namespace App\Entity;

use App\Repository\NodeRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: NodeRepository::class)]
#[ORM\Table(name: 'nodes')]
#[ORM\UniqueConstraint(name: 'uq_nodes_provider_node', columns: ['node_provider_id', 'provider_node_id'])]
class Node
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: NodeType::class)]
    #[ORM\JoinColumn(name: 'node_type_id', nullable: false)]
    private NodeType $nodeType;

    #[ORM\ManyToOne(targetEntity: NodeProvider::class)]
    #[ORM\JoinColumn(name: 'node_provider_id', nullable: false)]
    private NodeProvider $nodeProvider;

    /** Id of the original object at the provider, e.g. "n26013095" for an OSM node. */
    #[ORM\Column(name: 'provider_node_id', length: 64)]
    private string $providerNodeId = '';

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'created_by_user_id', nullable: false)]
    private User $createdByUser;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column]
    private float $latitude = 0.0;

    #[ORM\Column]
    private float $longitude = 0.0;

    #[ORM\Column(options: ['default' => true])]
    private bool $approved = true;

    /** @var Collection<int, NodeTag> */
    #[ORM\OneToMany(mappedBy: 'node', targetEntity: NodeTag::class)]
    private Collection $nodeTags;

    #[ORM\ManyToOne(targetEntity: self::class, inversedBy: 'children')]
    #[ORM\JoinColumn(name: 'parent_id', nullable: true, onDelete: 'SET NULL')]
    private ?Node $parent = null;

    /** @var Collection<int, Node> */
    #[ORM\OneToMany(mappedBy: 'parent', targetEntity: self::class)]
    private Collection $children;

    public function __construct()
    {
        $this->nodeTags = new ArrayCollection();
        $this->children = new ArrayCollection();
        $now = new \DateTimeImmutable();
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getNodeType(): NodeType
    {
        return $this->nodeType;
    }

    public function setNodeType(NodeType $nodeType): void
    {
        $this->nodeType = $nodeType;
    }

    public function getNodeProvider(): NodeProvider
    {
        return $this->nodeProvider;
    }

    public function setNodeProvider(NodeProvider $nodeProvider): void
    {
        $this->nodeProvider = $nodeProvider;
    }

    public function getProviderNodeId(): string
    {
        return $this->providerNodeId;
    }

    public function setProviderNodeId(string $providerNodeId): void
    {
        $this->providerNodeId = $providerNodeId;
    }

    public function getCreatedByUser(): User
    {
        return $this->createdByUser;
    }

    public function setCreatedByUser(User $createdByUser): void
    {
        $this->createdByUser = $createdByUser;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function isApproved(): bool
    {
        return $this->approved;
    }

    public function setApproved(bool $approved): void
    {
        $this->approved = $approved;
    }

    public function getLatitude(): float
    {
        return $this->latitude;
    }

    public function setLatitude(float $latitude): void
    {
        $this->latitude = $latitude;
    }

    public function getLongitude(): float
    {
        return $this->longitude;
    }

    public function setLongitude(float $longitude): void
    {
        $this->longitude = $longitude;
    }

    /** @return Collection<int, NodeTag> */
    public function getNodeTags(): Collection
    {
        return $this->nodeTags;
    }

    /**
     * Distinct tags added to this node by any user.
     *
     * @return list<Tag>
     */
    public function getTags(): array
    {
        $tags = [];
        foreach ($this->nodeTags as $nodeTag) {
            $tags[$nodeTag->getTag()->getId()] = $nodeTag->getTag();
        }

        return array_values($tags);
    }

    /**
     * Records that the given user added the tag to this node. Returns null
     * when that user already added the same tag to this node.
     */
    public function addTag(Tag $tag, User $user): ?NodeTag
    {
        foreach ($this->nodeTags as $nodeTag) {
            if ($nodeTag->getTag() === $tag && $nodeTag->getCreatedByUser() === $user) {
                return null;
            }
        }

        $nodeTag = new NodeTag($this, $tag, $user);
        $this->nodeTags->add($nodeTag);

        return $nodeTag;
    }

    // EasyAdmin renders association selects through this.
    public function __toString(): string
    {
        $provider = isset($this->nodeProvider) ? $this->nodeProvider->getName() : '';

        return $provider !== '' ? $provider.' '.$this->providerNodeId : $this->providerNodeId;
    }

    public function getParent(): ?Node
    {
        return $this->parent;
    }

    /** @return Collection<int, Node> */
    public function getChildren(): Collection
    {
        return $this->children;
    }

    public function setParent(Node $parent): void
    {
        if ($parent === $this) {
            throw new \InvalidArgumentException('A node cannot be its own parent.');
        }
        if ($this->parent === $parent) {
            return;
        }
        if ($this->parent !== null) {
            throw new \InvalidArgumentException('A node can only have one parent.');
        }
        if ($parent->getParent() !== null || !$this->children->isEmpty()) {
            throw new \InvalidArgumentException('Only a parent and its direct children are supported.');
        }
        if ($this->getNodeProvider()->getName() !== 'local') {
            throw new \InvalidArgumentException('Only custom nodes can be children.');
        }

        $this->parent = $parent;
        $parent->children->add($this);
    }

    /**
     * Internal: the parent node is being deleted. Mirrors the database's
     * ON DELETE SET NULL on nodes.parent_id so the in-memory entity stays in
     * sync with the row. Not a user-facing re-parent operation: setParent
     * keeps its one-parent rule.
     */
    public function detachParent(): void
    {
        if ($this->parent === null) {
            return;
        }

        $this->parent->children->removeElement($this);
        $this->parent = null;
    }
}
