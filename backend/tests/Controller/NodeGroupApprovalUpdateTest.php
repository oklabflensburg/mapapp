<?php

namespace App\Tests\Controller;

use App\Doctrine\NodeGroupApprovalUpdateListener;
use App\Entity\Node;
use App\Entity\NodeGroup;
use App\Entity\NodeProvider;
use App\Entity\NodeTag;
use App\Entity\NodeType;
use App\Entity\Tag;
use App\Entity\User;
use App\Tests\Mercure\RecordingHub;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Approving an observation relation publishes a Mercure update about the
 * relation, so connected frontends can refresh their map immediately —
 * both when an admin approves a pending observation in the review queue
 * and when an admin's own save self-approves. The update announces the
 * relation identity only; the per-user payload is never broadcast.
 */
final class NodeGroupApprovalUpdateTest extends WebTestCase
{
    use CreatesUsers;

    private ?NodeGroup $group = null;

    /** @var list<int> */
    private array $nodeIds = [];

    protected function tearDown(): void
    {
        $manager = static::getContainer()->get('doctrine')->getManager();
        if (!$manager->isOpen()) {
            $manager = static::getContainer()->get('doctrine')->resetManager();
        }
        if ($this->group !== null) {
            $group = $manager->find(NodeGroup::class, $this->group->getId());
            if ($group !== null) {
                $manager->remove($group);
            }
        }
        foreach ($this->nodeIds as $id) {
            $node = $manager->find(Node::class, $id);
            if ($node !== null) {
                $manager->remove($node);
            }
        }
        $manager->flush();

        parent::tearDown();
    }

    public function testApprovingRelationObservationPublishesUpdate(): void
    {
        $client = static::createClient();
        $editor = $this->createUser('group-approval-update-editor@example.test', ['editor']);
        $manager = static::getContainer()->get('doctrine')->getManager();

        $nodeType = $manager->getRepository(NodeType::class)->findOneBy([]);
        if ($nodeType === null) {
            $nodeType = new NodeType();
            $nodeType->setName('place');
            $manager->persist($nodeType);
        }
        $nodeProvider = $manager->getRepository(NodeProvider::class)->findOneBy([]);
        if ($nodeProvider === null) {
            $nodeProvider = new NodeProvider();
            $nodeProvider->setName('local');
            $manager->persist($nodeProvider);
        }

        $identity = bin2hex(random_bytes(8));
        $this->group = new NodeGroup();
        $this->group->setCreatedByUser($editor);
        $manager->persist($this->group);
        $nodes = [];
        foreach ([0, 1] as $position) {
            $node = new Node();
            $node->setNodeType($nodeType);
            $node->setNodeProvider($nodeProvider);
            $node->setProviderNodeId('group-approval-update-'.$identity.'-'.$position);
            $node->setCreatedByUser($editor);
            $node->setLatitude(54.791 + 0.001 * $position);
            $node->setLongitude(9.437);
            $manager->persist($node);
            $nodes[] = $node;
            $member = new \App\Entity\NodeGroupMember($this->group, $node, $position);
            $manager->persist($member);
            $this->group->getMembers()->add($member);
        }
        $tag = new Tag();
        $tag->setKey('surface');
        $tag->setValue('asphalt-'.$identity);
        $manager->persist($tag);
        $groupTag = new \App\Entity\NodeGroupTag($this->group, $tag, $editor);
        $manager->persist($groupTag);
        $this->group->getGroupTags()->add($groupTag);
        $manager->flush();
        $this->nodeIds = array_map(static fn (Node $node): int => $node->getId(), $nodes);

        $client->loginUser($this->createUser('group-approval-update-admin@example.test', ['admin']));
        $crawler = $client->request('GET', '/admin/pending-relation-observation/'.$this->group->getId().'/edit');
        self::assertResponseIsSuccessful();
        $form = $crawler
            ->filter(sprintf('form[action="/admin/node-group-tag/%d/approve"] button[name$="[approve]"]', $groupTag->getId()))
            ->form();
        $client->submit($form);
        self::assertResponseRedirects();

        // The kernel reboots per request; the container that served the
        // approval holds the hub instance that recorded the publication.
        $hub = static::getContainer()->get(RecordingHub::class);

        self::assertCount(1, $hub->updates);
        $update = $hub->updates[0];
        self::assertSame([NodeGroupApprovalUpdateListener::TOPIC], $update->getTopics());
        self::assertSame(['id' => $this->group->getId()], json_decode($update->getData(), true));
    }

    public function testAdminSaveSelfApprovalPublishesUpdate(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('group-approval-save-admin@example.test', ['admin']));

        $identity = bin2hex(random_bytes(8));
        $client->jsonRequest('POST', '/api/node-groups', [
            'members' => [
                ['providerNodeId' => 'group-approval-save-'.$identity.'-a', 'latitude' => 54.791, 'longitude' => 9.437],
                ['providerNodeId' => 'group-approval-save-'.$identity.'-b', 'latitude' => 54.792, 'longitude' => 9.438],
            ],
            'tags' => [['key' => 'surface', 'value' => 'asphalt-'.$identity]],
        ]);
        self::assertResponseStatusCodeSame(201);
        $saved = json_decode($client->getResponse()->getContent(), true);
        $groupId = $saved['id'];
        $this->nodeIds = array_map(static fn (array $member): int => $member['id'], $saved['members']);

        $hub = static::getContainer()->get(RecordingHub::class);
        self::assertCount(1, $hub->updates);
        self::assertSame([NodeGroupApprovalUpdateListener::TOPIC], $hub->updates[0]->getTopics());
        self::assertSame(['id' => $groupId], json_decode($hub->updates[0]->getData(), true));
    }
}
