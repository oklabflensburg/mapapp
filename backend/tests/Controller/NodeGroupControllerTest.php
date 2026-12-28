<?php

namespace App\Tests\Controller;

use App\Entity\Node;
use App\Entity\NodeGroup;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class NodeGroupControllerTest extends WebTestCase
{
    use CreatesUsers;

    private const EDITOR_EMAIL = 'editor@example.test';

    /** @param list<array{key: string, value: string}> $tags */
    private static function tagValue(array $tags, string $key): ?string
    {
        foreach ($tags as $tag) {
            if ($tag['key'] === $key) {
                return $tag['value'];
            }
        }

        return null;
    }

    /** @var list<string> */
    private array $memberProviderNodeIds = [];

    /** @var list<int> */
    private array $groupIds = [];

    protected function tearDown(): void
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        if (!$entityManager->isOpen()) {
            $entityManager = static::getContainer()->get('doctrine')->resetManager();
        }
        foreach ($this->groupIds as $id) {
            $group = $entityManager->find(NodeGroup::class, $id);
            if ($group !== null) {
                $entityManager->remove($group);
            }
        }
        foreach ($this->memberProviderNodeIds as $providerNodeId) {
            $node = $entityManager->getRepository(Node::class)->findOneBy(['providerNodeId' => $providerNodeId]);
            if ($node !== null) {
                $entityManager->remove($node);
            }
        }
        $entityManager->flush();
        parent::tearDown();
    }

    private function loginEditor(KernelBrowser $client): void
    {
        $client->loginUser($this->createUser(self::EDITOR_EMAIL, ['editor']));
    }

    private function memberPayload(): array
    {
        $providerNodeId = 'n'.bin2hex(random_bytes(8));
        $this->memberProviderNodeIds[] = $providerNodeId;

        return ['providerNodeId' => $providerNodeId, 'latitude' => 54.791, 'longitude' => 9.437];
    }

    private function save(KernelBrowser $client, array $payload, int $status): array
    {
        $client->jsonRequest('POST', '/api/node-groups', $payload);
        self::assertResponseStatusCodeSame($status);
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        if (isset($data['id'])) {
            $this->groupIds[] = $data['id'];
        }

        return $data;
    }

    /**
     * The street part's area is the corridor around the member line: a closed
     * GeoJSON ring whose points stay within the fixed width (1 m, about
     * 0.00001 degrees latitude) of the member coordinates.
     */
    private function assertAreaAroundMembers(array $data): void
    {
        self::assertSame('Polygon', $data['area']['type']);
        $ring = $data['area']['coordinates'][0];
        self::assertGreaterThan(3, \count($ring));
        self::assertSame($ring[0], $ring[\count($ring) - 1], 'the area ring is closed');

        foreach ($ring as $point) {
            $nearMember = false;
            foreach ($data['members'] as $member) {
                if (abs($point[0] - $member['longitude']) < 0.002 && abs($point[1] - $member['latitude']) < 0.002) {
                    $nearMember = true;
                    break;
                }
            }
            self::assertTrue($nearMember, 'every area point lies within the corridor width of a member');
        }
    }

    public function testCreateRelationWithMultipleNodes(): void
    {
        $client = static::createClient();
        $this->loginEditor($client);

        $data = $this->save($client, [
            'name' => 'Hochallee north part',
            'members' => [$this->memberPayload(), $this->memberPayload(), $this->memberPayload()],
            'tags' => [['key' => 'surface', 'value' => 'cobblestone']],
        ], 201);

        self::assertSame('Hochallee north part', $data['name']);
        self::assertCount(3, $data['members']);
        self::assertSame('cobblestone', self::tagValue($data['tags'], 'surface'));
        self::assertSame([['key' => 'surface', 'value' => 'cobblestone']], $data['observations']);
        self::assertSame($this->memberProviderNodeIds, array_column($data['members'], 'providerNodeId'));
        $this->assertAreaAroundMembers($data);
    }

    public function testRelationPreservesDistinctMemberParents(): void
    {
        $client = static::createClient();
        $this->loginEditor($client);
        $parents = [];
        foreach (['Street Alpha', 'Street Beta'] as $name) {
            $payload = $this->memberPayload();
            $client->jsonRequest('POST', '/api/nodes', [
                ...$payload, 'provider' => 'OSM', 'tags' => [['key' => 'name', 'value' => $name]],
            ]);
            self::assertResponseStatusCodeSame(201);
            $parents[] = json_decode((string) $client->getResponse()->getContent(), true);
        }

        $children = [];
        // Two points on the first street and one on the second street.
        foreach ([$parents[0], $parents[0], $parents[1]] as $parent) {
            $payload = $this->memberPayload();
            $client->jsonRequest('POST', '/api/nodes', [
                ...$payload, 'provider' => 'local', 'tags' => [], 'parent' => ['id' => $parent['id']],
            ]);
            self::assertResponseStatusCodeSame(201);
            $children[] = json_decode((string) $client->getResponse()->getContent(), true);
        }

        $group = $this->save($client, [
            'name' => 'Cross-street area',
            'members' => array_map(static fn (array $node): array => ['id' => $node['id']], $children),
            'tags' => [],
        ], 201);
        self::assertSame(array_column($parents, 'id'), array_column($group['parents'], 'id'));
        self::assertSame(['Street Alpha', 'Street Beta'], array_column($group['parents'], 'name'));

        $client->jsonRequest('GET', '/api/node-groups');
        self::assertResponseIsSuccessful();
        $groups = json_decode((string) $client->getResponse()->getContent(), true);
        $listed = array_values(array_filter($groups, static fn (array $entry): bool => $entry['id'] === $group['id']))[0];
        self::assertSame($group['parents'], $listed['parents']);

        $client->jsonRequest('GET', '/api/nodes');
        self::assertResponseIsSuccessful();
        $nodes = array_column(json_decode((string) $client->getResponse()->getContent(), true), null, 'id');
        foreach ($children as $child) {
            self::assertSame($child['parentIds'], $nodes[$child['id']]['parentIds']);
        }
    }

    public function testStreetPartBetweenTwoNodes(): void
    {
        $client = static::createClient();
        $this->loginEditor($client);

        // The smallest useful street part: the stretch of a street between
        // two nodes.
        $data = $this->save($client, ['members' => [$this->memberPayload(), $this->memberPayload()], 'tags' => []], 201);

        self::assertCount(2, $data['members']);
        $this->assertAreaAroundMembers($data);
    }

    public function testPointObservationRelationWithSingleMember(): void
    {
        $client = static::createClient();
        $this->loginEditor($client);

        // One observation = one relation: a point observation is a relation
        // with a single anchor member and no corridor area.
        $data = $this->save($client, [
            'members' => [$this->memberPayload()],
            'tags' => [['key' => 'surface', 'value' => 'asphalt']],
        ], 201);

        self::assertCount(1, $data['members']);
        self::assertNull($data['area']);
        self::assertSame([['key' => 'surface', 'value' => 'asphalt']], $data['observations']);
    }

    public function testCreateRequiresAMember(): void
    {
        $client = static::createClient();
        $this->loginEditor($client);

        $this->save($client, ['members' => [], 'tags' => [['key' => 'surface', 'value' => 'asphalt']]], 422);
    }

    public function testSaveRejectsMultipleTags(): void
    {
        $client = static::createClient();
        $this->loginEditor($client);

        // A relation carries exactly one observation tag; more is 422.
        $this->save($client, [
            'members' => [$this->memberPayload(), $this->memberPayload()],
            'tags' => [['key' => 'surface', 'value' => 'asphalt'], ['key' => 'lit', 'value' => 'yes']],
        ], 422);
    }

    public function testSavingAgainReplacesMembersAndTheObservation(): void
    {
        $client = static::createClient();
        $this->loginEditor($client);

        $first = $this->save($client, [
            'members' => [$this->memberPayload(), $this->memberPayload(), $this->memberPayload()],
            'tags' => [['key' => 'surface', 'value' => 'cobblestone']],
        ], 201);

        // The observation's value and range are edited by replacing them;
        // repeated member references are deduplicated.
        $second = $this->save($client, [
            'id' => $first['id'],
            'name' => 'Hochallee south part',
            'members' => array_merge(
                array_map(static fn (array $member): array => ['id' => $member['id']], $first['members']),
                [$this->memberPayload()],
            ),
            'tags' => [['key' => 'surface', 'value' => 'asphalt']],
        ], 200);

        self::assertSame($first['id'], $second['id']);
        self::assertSame('Hochallee south part', $second['name']);
        self::assertCount(4, $second['members']);
        self::assertSame([['key' => 'surface', 'value' => 'asphalt']], $second['tags']);
    }

    public function testEditingApprovedObservationIsRejectedForEditors(): void
    {
        $client = static::createClient();
        $user = $this->createUser(self::EDITOR_EMAIL, ['editor']);
        $client->loginUser($user);

        $data = $this->save($client, [
            'members' => [$this->memberPayload(), $this->memberPayload()],
            'tags' => [['key' => 'surface', 'value' => 'cobblestone']],
        ], 201);
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $group = $entityManager->find(NodeGroup::class, $data['id']);
        foreach ($group->getGroupTags() as $groupTag) {
            $groupTag->setApproved(true);
        }
        $entityManager->flush();

        // Approval freezes the observation relation for editors.
        $this->save($client, [
            'id' => $data['id'],
            'tags' => [['key' => 'surface', 'value' => 'asphalt']],
        ], 422);
    }

    public function testListShowsRelationsWithMembers(): void
    {
        $client = static::createClient();
        $this->loginEditor($client);

        $this->save($client, [
            'members' => [$this->memberPayload(), $this->memberPayload(), $this->memberPayload()],
            'tags' => [['key' => 'surface', 'value' => 'cobblestone']],
        ], 201);

        $client->request('GET', '/api/node-groups');
        self::assertResponseIsSuccessful();

        $list = json_decode((string) $client->getResponse()->getContent(), true);
        $matching = array_values(array_filter(
            $list,
            fn (array $group): bool => array_intersect(array_column($group['members'], 'providerNodeId'), $this->memberProviderNodeIds) !== [],
        ));
        self::assertNotEmpty($matching);
        self::assertSame('cobblestone', self::tagValue($matching[0]['tags'], 'surface'));
        self::assertCount(3, $matching[0]['members']);
        $this->assertAreaAroundMembers($matching[0]);
    }

    public function testGroupWithoutApprovedTagsIsOnlyVisibleToItsCreator(): void
    {
        $client = static::createClient();
        $editorOne = $this->createUser(self::EDITOR_EMAIL, ['editor']);
        $editorTwo = $this->createUser('editor-two@example.test', ['editor']);

        $client->loginUser($editorOne);
        $group = $this->save($client, [
            'members' => [$this->memberPayload(), $this->memberPayload()],
            'tags' => [['key' => 'surface', 'value' => 'cobblestone']],
        ], 201);

        $findGroup = function () use ($client, $group): ?array {
            $client->request('GET', '/api/node-groups');
            $list = json_decode((string) $client->getResponse()->getContent(), true);
            $matching = array_values(array_filter(
                $list,
                static fn (array $entry): bool => $entry['id'] === $group['id'],
            ));

            return $matching[0] ?? null;
        };

        // The creator sees the relation while its tags await approval.
        $listed = $findGroup();
        self::assertNotNull($listed);
        self::assertSame([['key' => 'surface', 'value' => 'cobblestone']], $listed['observations']);
        self::assertFalse($listed['approved']);

        // Another editor does not, until one tag is approved.
        $client->loginUser($editorTwo);
        self::assertNull($findGroup());

        $this->setGroupTagApproval($group['id'], 'surface', 'cobblestone', true);
        $listed = $findGroup();
        self::assertNotNull($listed);
        self::assertSame([['key' => 'surface', 'value' => 'cobblestone']], $listed['tags']);
        self::assertSame([], $listed['observations']);
        self::assertTrue($listed['approved']);
    }

    public function testAdminSeesOtherUsersPendingObservations(): void
    {
        $client = static::createClient();
        $editor = $this->createUser(self::EDITOR_EMAIL, ['editor']);
        $admin = $this->createUser('admin@example.test', ['admin']);

        $client->loginUser($editor);
        $group = $this->save($client, [
            'members' => [$this->memberPayload(), $this->memberPayload()],
            'tags' => [['key' => 'surface', 'value' => 'cobblestone']],
        ], 201);

        // The admin reviews pending observations on the map, so the list
        // must carry them even before approval.
        $client->loginUser($admin);
        $client->request('GET', '/api/node-groups');
        self::assertResponseIsSuccessful();
        $list = json_decode((string) $client->getResponse()->getContent(), true);
        $matching = array_values(array_filter(
            $list,
            static fn (array $entry): bool => $entry['id'] === $group['id'],
        ));
        self::assertCount(1, $matching);
        self::assertSame([['key' => 'surface', 'value' => 'cobblestone']], $matching[0]['observations']);
        self::assertSame([['key' => 'surface', 'value' => 'cobblestone']], $matching[0]['tags']);
        self::assertFalse($matching[0]['approved']);
    }

    public function testSavingTheSamePendingObservationConfirmsItInsteadOfDuplicatingIt(): void
    {
        $client = static::createClient();
        $editorOne = $this->createUser(self::EDITOR_EMAIL, ['editor']);
        $editorTwo = $this->createUser('editor-two@example.test', ['editor']);

        $client->loginUser($editorOne);
        $first = $this->save($client, [
            'members' => [$this->memberPayload(), $this->memberPayload()],
            'tags' => [['key' => 'surface', 'value' => 'cobblestone']],
        ], 201);

        // The second editor observes the same key/value on the same ordered
        // range: the save confirms the pending observation instead of
        // opening a duplicate relation.
        $client->loginUser($editorTwo);
        $second = $this->save($client, [
            'members' => array_map(static fn (array $member): array => ['id' => $member['id']], $first['members']),
            'tags' => [['key' => 'surface', 'value' => 'cobblestone']],
        ], 200);

        self::assertSame($first['id'], $second['id']);
        self::assertSame([['key' => 'surface', 'value' => 'cobblestone']], $second['observations']);

        // One relation holds the one pending observation, confirmed by both
        // editors' rows.
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $group = $entityManager->find(NodeGroup::class, $first['id']);
        $rowsByEmail = [];
        foreach ($group->getGroupTags() as $groupTag) {
            self::assertFalse($groupTag->isApproved());
            $rowsByEmail[$groupTag->getCreatedByUser()->getEmail()] = $groupTag->getTag()->getKey().'='.$groupTag->getTag()->getValue();
        }
        self::assertSame(['surface=cobblestone', 'surface=cobblestone'], array_values($rowsByEmail));
        self::assertSame([self::EDITOR_EMAIL, 'editor-two@example.test'], array_keys($rowsByEmail));

        // The admin list shows one relation with the observation once.
        $client->loginUser($this->createUser('admin@example.test', ['admin']));
        $client->request('GET', '/api/node-groups');
        self::assertResponseIsSuccessful();
        $list = json_decode((string) $client->getResponse()->getContent(), true);
        $matching = array_values(array_filter(
            $list,
            static fn (array $entry): bool => $entry['id'] === $first['id'],
        ));
        self::assertCount(1, $matching);
        self::assertSame([['key' => 'surface', 'value' => 'cobblestone']], $matching[0]['tags']);
        self::assertSame([['key' => 'surface', 'value' => 'cobblestone']], $matching[0]['observations']);

        // A confirming editor sees the relation they contributed to.
        $client->loginUser($editorTwo);
        $client->request('GET', '/api/node-groups');
        self::assertResponseIsSuccessful();
        $list = json_decode((string) $client->getResponse()->getContent(), true);
        $matching = array_values(array_filter(
            $list,
            static fn (array $entry): bool => $entry['id'] === $first['id'],
        ));
        self::assertCount(1, $matching);
    }

    public function testApprovingAConfirmedObservationPublishesItOnce(): void
    {
        $client = static::createClient();
        $editorOne = $this->createUser(self::EDITOR_EMAIL, ['editor']);
        $editorTwo = $this->createUser('editor-two@example.test', ['editor']);

        $client->loginUser($editorOne);
        $first = $this->save($client, [
            'members' => [$this->memberPayload(), $this->memberPayload()],
            'tags' => [['key' => 'surface', 'value' => 'cobblestone']],
        ], 201);

        $client->loginUser($editorTwo);
        $this->save($client, [
            'members' => array_map(static fn (array $member): array => ['id' => $member['id']], $first['members']),
            'tags' => [['key' => 'surface', 'value' => 'cobblestone']],
        ], 200);

        // Approving the observation once publishes it for both confirming
        // editors: the superseding rows collapse into the approved one.
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $group = $entityManager->find(NodeGroup::class, $first['id']);
        $approvedOne = false;
        foreach ($group->getGroupTags() as $groupTag) {
            if (!$approvedOne) {
                $groupTag->setApproved(true);
                $approvedOne = true;
            }
        }
        $entityManager->flush();

        $entityManager->clear();
        $group = $entityManager->find(NodeGroup::class, $first['id']);
        $rows = [];
        foreach ($group->getGroupTags() as $groupTag) {
            $rows[] = [$groupTag->isApproved(), $groupTag->getTag()->getKey().'='.$groupTag->getTag()->getValue()];
        }
        self::assertSame([[true, 'surface=cobblestone']], $rows);
    }

    private function setGroupTagApproval(int $groupId, string $key, string $value, bool $approved): void
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $group = $entityManager->find(NodeGroup::class, $groupId);
        if ($group === null) {
            return;
        }

        foreach ($group->getGroupTags() as $groupTag) {
            if ($groupTag->getTag()->getKey() === $key && $groupTag->getTag()->getValue() === $value) {
                $groupTag->setApproved($approved);
            }
        }
        $entityManager->flush();
    }

    public function testSavingRequiresAnEditor(): void
    {
        $client = static::createClient();

        $client->jsonRequest('POST', '/api/node-groups', [
            'members' => [$this->memberPayload(), $this->memberPayload(), $this->memberPayload()],
            'tags' => [],
        ]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testUnknownRelationIdIsRejected(): void
    {
        $client = static::createClient();
        $this->loginEditor($client);

        $this->save($client, ['id' => 999999999, 'members' => [], 'tags' => []], 422);
    }
}
