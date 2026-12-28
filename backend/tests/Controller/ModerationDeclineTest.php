<?php

namespace App\Tests\Controller;

use App\Entity\Node;
use App\Entity\NodeGroup;
use App\Entity\NodeGroupTag;
use App\Entity\NodeTag;
use App\Entity\Tag;
use App\Entity\User;
use App\Repository\NodeProviderRepository;
use App\Repository\NodeTypeRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ModerationDeclineTest extends WebTestCase
{
    use CreatesUsers;

    private array $objects = [];

    protected function tearDown(): void
    {
        $manager = static::getContainer()->get('doctrine')->getManager();
        foreach ($this->objects as [$class, $id]) {
            $object = $manager->find($class, $id);
            if ($object !== null) {
                $manager->remove($object);
            }
        }
        $manager->flush();
        parent::tearDown();
    }

    private function scope(bool $area, User $author): Node|NodeGroup
    {
        $manager = static::getContainer()->get('doctrine')->getManager();
        if ($area) {
            $scope = new NodeGroup();
            $scope->setName('Decline test '.bin2hex(random_bytes(8)));
        } else {
            $scope = new Node();
            $scope->setNodeType(static::getContainer()->get(NodeTypeRepository::class)->findOrCreate('user'));
            $scope->setNodeProvider(static::getContainer()->get(NodeProviderRepository::class)->findOrCreate('local'));
            $scope->setProviderNodeId('decline-'.bin2hex(random_bytes(8)));
            $scope->setApproved(false);
        }
        $scope->setCreatedByUser($author);
        $manager->persist($scope);
        $manager->flush();
        $this->objects[] = [$scope::class, $scope->getId()];

        return $scope;
    }

    private function tag(): Tag
    {
        $tag = new Tag();
        $tag->setKey('decline_test');
        $tag->setValue(bin2hex(random_bytes(8)));
        $manager = static::getContainer()->get('doctrine')->getManager();
        $manager->persist($tag);
        $manager->flush();
        $this->objects[] = [Tag::class, $tag->getId()];

        return $tag;
    }

    private function observation(Node|NodeGroup $scope, Tag $tag, User $author, bool $approved = false): NodeTag|NodeGroupTag
    {
        $entry = $scope->addTag($tag, $author);
        $entry->setApproved($approved);
        $manager = static::getContainer()->get('doctrine')->getManager();
        $manager->persist($entry);
        $manager->flush();

        return $entry;
    }

    public static function tagKinds(): iterable
    {
        yield 'node' => [false];
        yield 'area' => [true];
    }

    public function testDecliningTheOnlyObservationOfANamelessRelationRemovesIt(): void
    {
        $client = static::createClient();
        $editor = $this->createUser('decline-nameless-editor@example.test', ['editor']);
        $admin = $this->createUser('decline-nameless-admin@example.test', ['admin']);
        $manager = static::getContainer()->get('doctrine')->getManager();

        // An observation relation without a name carries nothing but its
        // observation; declining that observation must not leave the empty
        // relation behind as a pending line on the map (R1).
        $scope = new NodeGroup();
        $scope->setCreatedByUser($editor);
        $manager->persist($scope);
        $manager->flush();
        $this->objects[] = [NodeGroup::class, $scope->getId()];
        $entry = $this->observation($scope, $this->tag(), $editor);

        $client->loginUser($admin);
        $url = '/admin/node-group-tag/'.$entry->getId().'/decline';
        $form = $client->request('GET', '/admin/pending-relation-observation/'.$scope->getId().'/edit')
            ->filter('form[action="'.$url.'"]')->form();
        $client->submit($form);
        self::assertResponseRedirects();

        $manager = static::getContainer()->get('doctrine')->getManager();
        $manager->clear();
        self::assertNull($manager->find(NodeGroupTag::class, $entry->getId()));
        self::assertNull($manager->find(NodeGroup::class, $scope->getId()));
    }

    #[DataProvider('tagKinds')]
    public function testDecliningTagDeletesOnlyGroupedPendingObservationsHere(bool $area): void
    {
        $client = static::createClient();
        $editor = $this->createUser('decline-editor@example.test', ['editor']);
        $secondEditor = $this->createUser('decline-editor-two@example.test', ['editor']);
        $admin = $this->createUser('decline-admin@example.test', ['admin']);
        $scope = $this->scope($area, $editor);
        $elsewhere = $this->scope($area, $editor);
        $tag = $this->tag();
        $approved = $this->observation($scope, $tag, $admin, true);
        $entry = $this->observation($scope, $tag, $editor);
        $duplicate = $this->observation($scope, $tag, $secondEditor);
        $other = $this->observation($elsewhere, $tag, $editor);
        $different = $this->observation($scope, $this->tag(), $editor);
        $kind = $area ? 'node-group-tag' : 'node-tag';
        $url = '/admin/'.$kind.'/'.$entry->getId().'/decline';
        $screen = $area ? 'pending-relation-observation' : 'pending-observation';
        $reviewUrl = '/admin/'.$screen.'/'.$scope->getId().'/edit';

        $client->loginUser($editor);
        $client->request('POST', $url);
        self::assertResponseStatusCodeSame(403);
        $client->loginUser($admin);
        $client->request('POST', $url, ['_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', $reviewUrl);
        self::assertResponseIsSuccessful();
        // Decline uses its own form, independent of translation draft validation.
        self::assertSelectorExists('button[form="decline-'.str_replace('-', '_', $kind).'-'.$entry->getId().'"]');
        $form = $client->getCrawler()->filter('form[action="'.$url.'"]')->form();
        $client->submit($form, [], ['HTTP_REFERER' => 'http://localhost'.$reviewUrl]);
        self::assertResponseRedirects($reviewUrl);
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        $manager = static::getContainer()->get('doctrine')->getManager();
        $manager->clear();
        self::assertNull($manager->find($entry::class, $entry->getId()));
        self::assertNull($manager->find($duplicate::class, $duplicate->getId()));
        self::assertNotNull($manager->find($approved::class, $approved->getId()));
        self::assertNotNull($manager->find($other::class, $other->getId()));
        self::assertNotNull($manager->find($different::class, $different->getId()));
        self::assertNotNull($manager->find($scope::class, $scope->getId()));
        self::assertNotNull($manager->find(Tag::class, $tag->getId()));

        // A tag approved after rendering also survives a stale Decline action.
        $differentUrl = '/admin/'.$kind.'/'.$different->getId().'/decline';
        $staleForm = $client->getCrawler()->filter('form[action="'.$differentUrl.'"]')->form();
        $manager->find($different::class, $different->getId())->setApproved(true);
        $manager->flush();
        $client->submit($staleForm);
        self::assertResponseStatusCodeSame(409);
        $manager = static::getContainer()->get('doctrine')->getManager();
        self::assertNotNull($manager->find($different::class, $different->getId()));
    }
}
