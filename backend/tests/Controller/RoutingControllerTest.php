<?php

namespace App\Tests\Controller;

use App\Api\SaveTagPrioritiesRequest;
use App\Entity\Node;
use App\Entity\NodeTag;
use App\Entity\User;
use App\Repository\NodeProviderRepository;
use App\Repository\NodeTypeRepository;
use App\Repository\TagRepository;
use App\Service\TagPriorityManager;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class RoutingControllerTest extends WebTestCase
{
    use CreatesUsers;
    public function testRouteReturnsShortestWalk(): void
    {
        $client = static::createClient();
        static::getContainer()->set('http_client', new MockHttpClient(
            new MockResponse((string) json_encode([
                'paths' => [
                    [
                        'distance' => 1234.56,
                        'time' => 900000,
                        'points' => ['coordinates' => [[9.43, 54.79], [9.44, 54.80]]],
                    ],
                ],
            ])),
        ));

        $client->request('GET', '/api/route?fromLat=54.791&fromLon=9.437&toLat=54.801&toLon=9.447');

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['distance' => 1235, 'time' => 900, 'points' => [[54.79, 9.43], [54.80, 9.44]]],
            json_decode((string) $client->getResponse()->getContent(), true),
        );
    }

    public function testRouteReportsUnroutablePoints(): void
    {
        $client = static::createClient();
        static::getContainer()->set('http_client', new MockHttpClient(
            new MockResponse('{"message":"Connection between locations not found"}', ['http_code' => 400]),
        ));

        $client->request('GET', '/api/route?fromLat=54.791&fromLon=9.437&toLat=54.801&toLon=9.447');

        self::assertSame(422, $client->getResponse()->getStatusCode());
        self::assertSame(
            ['error' => 'no_route'],
            json_decode((string) $client->getResponse()->getContent(), true),
        );
    }

    public function testRouteRejectsMissingCoordinates(): void
    {
        $client = static::createClient();

        $client->request('GET', '/api/route?fromLat=54.791&fromLon=9.437');

        self::assertSame(422, $client->getResponse()->getStatusCode());
    }

    public function testRouteRejectsOutOfRangeLatitude(): void
    {
        $client = static::createClient();

        $client->request('GET', '/api/route?fromLat=95&fromLon=9.437&toLat=54.801&toLon=9.447');

        self::assertSame(422, $client->getResponse()->getStatusCode());
    }

    public function testRouteUsesTheFootProfileForAnonymousVisitors(): void
    {
        $client = static::createClient();
        $requestedUrls = [];
        static::getContainer()->set('http_client', new MockHttpClient(
            function (string $method, string $url, array $options) use (&$requestedUrls): MockResponse {
                $requestedUrls[] = $method.' '.$url;

                return new MockResponse((string) json_encode([
                    'paths' => [
                        [
                            'distance' => 1234.56,
                            'time' => 900000,
                            'points' => ['coordinates' => [[9.43, 54.79], [9.44, 54.80]]],
                        ],
                    ],
                ]));
            },
        ));

        $client->request('GET', '/api/route?fromLat=54.791&fromLon=9.437&toLat=54.801&toLon=9.447');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $requestedUrls);
        self::assertStringContainsString('profile=foot', $requestedUrls[0]);
        // Without tag preferences no custom model is sent; the profile's
        // own custom model from graphhopper.yml applies.
        self::assertStringContainsString('GET ', $requestedUrls[0]);
    }

    public function testRouteAppliesTheUsersStairsPriority(): void
    {
        $client = static::createClient();
        $user = $this->createUser('route-priorities@example.test', []);
        $client->loginUser($user);
        // No node tagged stairs may linger from another test: it would add
        // an area statement to the asserted custom model.
        $this->removeTaggedNode('stairs');
        static::getContainer()->get(TagPriorityManager::class)->save(
            $user,
            new SaveTagPrioritiesRequest(['stairs' => 'avoid']),
        );

        $requests = [];
        static::getContainer()->set('http_client', new MockHttpClient(
            function (string $method, string $url, array $options) use (&$requests): MockResponse {
                $requests[] = ['method' => $method, 'url' => $url, 'body' => $options['body'] ?? null];

                return new MockResponse((string) json_encode([
                    'paths' => [
                        [
                            'distance' => 1234.56,
                            'time' => 900000,
                            'points' => ['coordinates' => [[9.43, 54.79], [9.44, 54.80]]],
                        ],
                    ],
                ]));
            },
        ));

        $client->request('GET', '/api/route?fromLat=54.791&fromLon=9.437&toLat=54.801&toLon=9.447');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $requests);
        self::assertSame('POST', $requests[0]['method']);
        $body = json_decode((string) $requests[0]['body'], true);
        self::assertSame('foot', $body['profile']);
        self::assertSame(
            [['if' => 'road_class == STEPS', 'multiply_by' => '0']],
            $body['custom_model']['priority'],
        );
    }

    public function testRouteForAUserWithoutPreferencesSendsNoCustomModel(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('route-neutral@example.test', []));

        $requests = [];
        static::getContainer()->set('http_client', new MockHttpClient(
            function (string $method, string $url, array $options) use (&$requests): MockResponse {
                $requests[] = ['method' => $method, 'url' => $url];

                return new MockResponse((string) json_encode([
                    'paths' => [
                        [
                            'distance' => 1234.56,
                            'time' => 900000,
                            'points' => ['coordinates' => [[9.43, 54.79], [9.44, 54.80]]],
                        ],
                    ],
                ]));
            },
        ));

        $client->request('GET', '/api/route?fromLat=54.791&fromLon=9.437&toLat=54.801&toLon=9.447');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $requests);
        self::assertSame('GET', $requests[0]['method']);
    }

    public function testRouteDetoursAroundAppNodesTaggedStairs(): void
    {
        $client = static::createClient();
        $user = $this->createUser('route-node-priorities@example.test', []);
        $client->loginUser($user);
        $this->removeTaggedNode('stairs');
        $this->createTaggedNode($user, 'stairs', 54.3235, 10.1385);
        static::getContainer()->get(TagPriorityManager::class)->save(
            $user,
            new SaveTagPrioritiesRequest(['stairs' => 'avoid']),
        );

        $requests = [];
        static::getContainer()->set('http_client', new MockHttpClient(
            function (string $method, string $url, array $options) use (&$requests): MockResponse {
                $requests[] = ['method' => $method, 'body' => $options['body'] ?? null];

                return new MockResponse((string) json_encode([
                    'paths' => [
                        [
                            'distance' => 1234.56,
                            'time' => 900000,
                            'points' => ['coordinates' => [[9.43, 54.79], [9.44, 54.80]]],
                        ],
                    ],
                ]));
            },
        ));

        try {
            $client->request('GET', '/api/route?fromLat=54.323&fromLon=10.137&toLat=54.324&toLon=10.140');

            self::assertResponseIsSuccessful();
            self::assertCount(1, $requests);
            self::assertSame('POST', $requests[0]['method']);
            $body = json_decode((string) $requests[0]['body'], true);
            $conditions = array_column($body['custom_model']['priority'], 'if');
            self::assertContains('road_class == STEPS', $conditions);
            self::assertContains('in_tag_stairs_1', $conditions);
            $feature = $body['custom_model']['areas']['features'][0];
            self::assertSame('tag_stairs_1', $feature['id']);
            self::assertSame('Polygon', $feature['geometry']['type']);
        } finally {
            $this->removeTaggedNode('stairs');
        }
    }

    public function testRouteForPreferringToiletsSendsInvertedAreaRules(): void
    {
        $client = static::createClient();
        $user = $this->createUser('route-toilet-prefer@example.test', []);
        $client->loginUser($user);
        $this->removeTaggedNode('toilets');
        $this->createTaggedNode($user, 'toilets', 54.3235, 10.1385);
        static::getContainer()->get(TagPriorityManager::class)->save(
            $user,
            new SaveTagPrioritiesRequest(['toilets' => 'strongly_prefer']),
        );

        $requests = [];
        static::getContainer()->set('http_client', new MockHttpClient(
            function (string $method, string $url, array $options) use (&$requests): MockResponse {
                $requests[] = ['method' => $method, 'body' => $options['body'] ?? null];

                return new MockResponse((string) json_encode([
                    'paths' => [
                        [
                            'distance' => 1234.56,
                            'time' => 900000,
                            'points' => ['coordinates' => [[9.43, 54.79], [9.44, 54.80]]],
                        ],
                    ],
                ]));
            },
        ));

        try {
            $client->request('GET', '/api/route?fromLat=54.323&fromLon=10.137&toLat=54.324&toLon=10.140');

            self::assertResponseIsSuccessful();
            self::assertCount(1, $requests);
            self::assertSame('POST', $requests[0]['method']);
            $body = json_decode((string) $requests[0]['body'], true);
            // Toilets has no OSM encoded value; preference is expressed by
            // penalizing everything outside the tagged node's area.
            self::assertSame(
                [['if' => '!in_tag_toilets_1', 'multiply_by' => '0.5']],
                $body['custom_model']['priority'],
            );
            self::assertSame('tag_toilets_1', $body['custom_model']['areas']['features'][0]['id']);
        } finally {
            $this->removeTaggedNode('toilets');
        }
    }

    public function testRouteAppliesTheUsersSelectedAspectValue(): void
    {
        $client = static::createClient();
        // The mocked GraphHopper must survive the observation request that
        // precedes the route requests.
        $client->disableReboot();
        $editor = $this->createUser('route-aspect-editor@example.test', ['editor']);
        $client->loginUser($editor);

        // One approved sidewalk width observation, recorded as "<80".
        $client->jsonRequest('POST', '/api/node-groups', ['members' => [
            ['providerNodeId' => 'n-aspect-value-1', 'latitude' => 54.791, 'longitude' => 9.437],
            ['providerNodeId' => 'n-aspect-value-2', 'latitude' => 54.792, 'longitude' => 9.438],
        ], 'tags' => [['key' => 'sidewalk.left.width', 'value' => '<80']]]);
        self::assertResponseIsSuccessful();
        $group = json_decode((string) $client->getResponse()->getContent(), true);
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $nodeGroup = $entityManager->find(\App\Entity\NodeGroup::class, $group['id']);
        foreach ($nodeGroup->getGroupTags() as $entry) {
            $entry->setApproved(true);
        }
        $entityManager->flush();

        try {
            $user = $this->createUser('route-aspect-value@example.test', []);
            $client->loginUser($user);
            $manager = static::getContainer()->get(TagPriorityManager::class);

            $requests = [];
            static::getContainer()->set('http_client', new MockHttpClient(
                function (string $method, string $url, array $options) use (&$requests): MockResponse {
                    $requests[] = ['method' => $method, 'body' => $options['body'] ?? null];

                    return new MockResponse((string) json_encode([
                        'paths' => [
                            [
                                'distance' => 1234.56,
                                'time' => 900000,
                                'points' => ['coordinates' => [[9.43, 54.79], [9.44, 54.80]]],
                            ],
                        ],
                    ]));
                },
            ));

            // Avoiding sidewalks narrower than 1.5 m also avoids the part
            // observed as "<80": the threshold covers every smaller token.
            $manager->save($user, new SaveTagPrioritiesRequest(['aspect.sidewalk-wide' => 'avoid'], ['aspect.sidewalk-wide' => '<150']));
            $client->request('GET', '/api/route?fromLat=54.791&fromLon=9.437&toLat=54.801&toLon=9.447');
            self::assertResponseIsSuccessful();
            self::assertSame('POST', $requests[0]['method']);
            $body = json_decode((string) $requests[0]['body'], true);
            self::assertSame(
                [['if' => 'in_tag_aspect_sidewalk_wide_1', 'multiply_by' => '0.01']],
                $body['custom_model']['priority'],
            );
            self::assertSame('tag_aspect_sidewalk_wide_1', $body['custom_model']['areas']['features'][0]['id']);

            // Preferring instead penalizes everything outside the matched
            // corridor.
            $manager->save($user, new SaveTagPrioritiesRequest(['aspect.sidewalk-wide' => 'prefer'], ['aspect.sidewalk-wide' => '<100']));
            $client->request('GET', '/api/route?fromLat=54.791&fromLon=9.437&toLat=54.801&toLon=9.447');
            self::assertResponseIsSuccessful();
            self::assertSame('POST', $requests[1]['method']);
            $body = json_decode((string) $requests[1]['body'], true);
            self::assertSame(
                [['if' => '!in_tag_aspect_sidewalk_wide_1', 'multiply_by' => '0.8']],
                $body['custom_model']['priority'],
            );
        } finally {
            $entityManager = static::getContainer()->get('doctrine')->getManager();
            if (!$entityManager->isOpen()) {
                $entityManager = static::getContainer()->get('doctrine')->resetManager();
            }
            $nodeGroup = $entityManager->find(\App\Entity\NodeGroup::class, $group['id']);
            if ($nodeGroup !== null) {
                $entityManager->remove($nodeGroup);
            }
            $entityManager->flush();
            foreach ($group['members'] as $member) {
                if ($node = $entityManager->find(Node::class, $member['id'])) {
                    $entityManager->remove($node);
                }
            }
            $entityManager->flush();
        }
    }

    public function testRouteWarnsWhenItCannotAvoidTheNarrowWay(): void
    {
        $client = static::createClient();
        // The mocked GraphHopper must survive the observation request that
        // precedes the route requests.
        $client->disableReboot();
        $editor = $this->createUser('route-warning-editor@example.test', ['editor']);
        $client->loginUser($editor);

        // One approved "<80" sidewalk observation: its corridor runs from
        // (9.437, 54.791) to (9.438, 54.792).
        $client->jsonRequest('POST', '/api/node-groups', ['members' => [
            ['providerNodeId' => 'n-aspect-warning-1', 'latitude' => 54.791, 'longitude' => 9.437],
            ['providerNodeId' => 'n-aspect-warning-2', 'latitude' => 54.792, 'longitude' => 9.438],
        ], 'tags' => [['key' => 'sidewalk.left.width', 'value' => '<80']]]);
        self::assertResponseIsSuccessful();
        $group = json_decode((string) $client->getResponse()->getContent(), true);
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $nodeGroup = $entityManager->find(\App\Entity\NodeGroup::class, $group['id']);
        foreach ($nodeGroup->getGroupTags() as $entry) {
            $entry->setApproved(true);
        }
        $entityManager->flush();

        try {
            $user = $this->createUser('route-warning@example.test', []);
            $client->loginUser($user);
            $manager = static::getContainer()->get(TagPriorityManager::class);
            $manager->save($user, new SaveTagPrioritiesRequest(['aspect.sidewalk-wide' => 'avoid'], ['aspect.sidewalk-wide' => '<80']));

            // The mocked GraphHopper first returns a route straight across
            // the corridor, then one far north of it.
            $responses = [
                new MockResponse((string) json_encode([
                    'paths' => [['distance' => 100, 'time' => 60000, 'points' => ['coordinates' => [[9.436, 54.7915], [9.439, 54.7915]]]]],
                ])),
                new MockResponse((string) json_encode([
                    'paths' => [['distance' => 100, 'time' => 60000, 'points' => ['coordinates' => [[9.436, 54.795], [9.439, 54.795]]]]],
                ])),
            ];
            static::getContainer()->set('http_client', new MockHttpClient(
                static function () use (&$responses): MockResponse {
                    return array_shift($responses) ?? new MockResponse('{}');
                },
            ));

            // An avoid rating soft-blocks the corridor (factor 0.01), so a
            // route that still crosses it warns about the preference.
            $client->request('GET', '/api/route?fromLat=54.7915&fromLon=9.436&toLat=54.7915&toLon=9.439');
            self::assertResponseIsSuccessful();
            $route = json_decode((string) $client->getResponse()->getContent(), true);
            self::assertSame([['tag' => 'aspect.sidewalk-wide']], $route['warnings']);

            // A route that detours around the corridor carries no warning.
            $client->request('GET', '/api/route?fromLat=54.795&fromLon=9.436&toLat=54.795&toLon=9.439');
            self::assertResponseIsSuccessful();
            $route = json_decode((string) $client->getResponse()->getContent(), true);
            self::assertArrayNotHasKey('warnings', $route);
        } finally {
            $entityManager = static::getContainer()->get('doctrine')->getManager();
            if (!$entityManager->isOpen()) {
                $entityManager = static::getContainer()->get('doctrine')->resetManager();
            }
            $nodeGroup = $entityManager->find(\App\Entity\NodeGroup::class, $group['id']);
            if ($nodeGroup !== null) {
                $entityManager->remove($nodeGroup);
            }
            $entityManager->flush();
            foreach ($group['members'] as $member) {
                if ($node = $entityManager->find(Node::class, $member['id'])) {
                    $entityManager->remove($node);
                }
            }
            $entityManager->flush();
        }
    }

    private function removeTaggedNode(string $tag): void
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $node = $entityManager->getRepository(Node::class)
            ->findOneBy(['providerNodeId' => self::taggedNodeId($tag)]);

        if ($node !== null) {
            $entityManager->remove($node);
            $entityManager->flush();
        }
    }

    private function createTaggedNode(User $user, string $tag, float $latitude, float $longitude): void
    {
        $container = static::getContainer();
        $entityManager = $container->get('doctrine')->getManager();

        $node = new Node();
        $node->setNodeType($container->get(NodeTypeRepository::class)->findOrCreate('user'));
        $node->setNodeProvider($container->get(NodeProviderRepository::class)->findOrCreate('OSM'));
        $node->setProviderNodeId(self::taggedNodeId($tag));
        $node->setCreatedByUser($user);
        $node->setLatitude($latitude);
        $node->setLongitude($longitude);
        $entityManager->persist($node);

        $entityManager->persist(new NodeTag(
            $node,
            $container->get(TagRepository::class)->findOrCreate($tag, 'yes'),
            $user,
        ));
        $entityManager->flush();
    }

    private static function taggedNodeId(string $tag): string
    {
        return 'n-'.$tag.'-priority-test';
    }
}
