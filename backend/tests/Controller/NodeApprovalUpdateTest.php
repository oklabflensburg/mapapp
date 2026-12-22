<?php

namespace App\Tests\Controller;

use App\Doctrine\NodeApprovalUpdateListener;
use App\Entity\Node;
use App\Entity\NodeProvider;
use App\Entity\NodeTag;
use App\Entity\NodeType;
use App\Entity\Tag;
use App\Tests\Mercure\RecordingHub;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Approving a node tag publishes a Mercure update about the newly approved
 * node, so connected frontends can refresh their map immediately. The update
 * announces the node identity only; the per-user node payload is never
 * broadcast.
 */
final class NodeApprovalUpdateTest extends WebTestCase
{
    use CreatesUsers;

    private ?Node $node = null;

    private ?Tag $tag = null;

    protected function tearDown(): void
    {
        if ($this->node !== null || $this->tag !== null) {
            $manager = static::getContainer()->get('doctrine')->getManager();
            if (!$manager->isOpen()) {
                $manager = static::getContainer()->get('doctrine')->resetManager();
            }
            if ($this->node !== null) {
                $manager->remove($manager->find(Node::class, $this->node->getId()));
            }
            if ($this->tag !== null) {
                $manager->remove($manager->find(Tag::class, $this->tag->getId()));
            }
            $manager->flush();
        }

        parent::tearDown();
    }

    public function testApprovingNodeTagPublishesUpdate(): void
    {
        $client = static::createClient();
        $editor = $this->createUser('approval-update-editor@example.test', ['editor']);

        $manager = static::getContainer()->get('doctrine')->getManager();

        $nodeType = $manager->getRepository(NodeType::class)->findOneBy([]);
        if ($nodeType === null) {
            $nodeType = new NodeType();
            $nodeType->setName('place');
            $manager->persist($nodeType);
        }

        // Earlier tests may have left other providers behind; pick the local
        // one explicitly so the assertion on the published payload is stable.
        $nodeProvider = $manager->getRepository(NodeProvider::class)->findOneBy(['name' => 'local']);
        if ($nodeProvider === null) {
            $nodeProvider = new NodeProvider();
            $nodeProvider->setName('local');
            $manager->persist($nodeProvider);
        }

        $identity = bin2hex(random_bytes(8));
        $this->tag = new Tag();
        $this->tag->setKey('access');
        $this->tag->setValue('yes-'.$identity);
        $manager->persist($this->tag);

        $this->node = new Node();
        $this->node->setNodeType($nodeType);
        $this->node->setNodeProvider($nodeProvider);
        $this->node->setProviderNodeId('approval-update-'.$identity);
        $this->node->setCreatedByUser($editor);
        // Local nodes await review; entity default is approved.
        $this->node->setApproved(false);
        $this->node->setLatitude(54.791);
        $this->node->setLongitude(9.437);
        $manager->persist($this->node);

        $nodeTag = new NodeTag($this->node, $this->tag, $editor);
        $this->node->getNodeTags()->add($nodeTag);
        $manager->persist($nodeTag);
        $manager->flush();

        $client->loginUser($this->createUser('admin-approval-update@example.test', ['admin']), 'admin');
        $this->approveNodeTag($client, $nodeTag);

        // The kernel reboots per request; the container that served the
        // approval holds the hub instance that recorded the publication.
        $hub = static::getContainer()->get(RecordingHub::class);

        self::assertCount(1, $hub->updates);
        $update = $hub->updates[0];
        self::assertSame([NodeApprovalUpdateListener::TOPIC], $update->getTopics());

        $data = json_decode($update->getData(), true);
        self::assertSame([
            'id' => $this->node->getId(),
            'provider' => 'local',
            'providerNodeId' => 'approval-update-'.$identity,
        ], $data);
    }

    /**
     * Approves the node tag through the review form on the node edit page,
     * as an admin would (see admin/_unapproved_tags.html.twig).
     */
    private function approveNodeTag(KernelBrowser $client, NodeTag $nodeTag): void
    {
        $crawler = $client->request('GET', '/admin/node/'.$nodeTag->getNode()->getId().'/edit');
        self::assertResponseIsSuccessful();

        $form = $crawler
            ->filter(sprintf('form[action="/admin/node-tag/%d/approve"]', $nodeTag->getId()))
            ->form();
        $client->submit($form);
        self::assertResponseRedirects();
    }
}
