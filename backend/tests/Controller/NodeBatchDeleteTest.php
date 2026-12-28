<?php

namespace App\Tests\Controller;

use App\Controller\Admin\NodeCrudController;
use App\Entity\Node;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Regression test for the Nodes batch delete: EasyAdmin loads the whole
 * selection into one unit of work and deletes entities one by one with a
 * flush per entity. Deleting a parent node left its managed children
 * pointing at the removed entity, which Doctrine reports as a new entity on
 * the next flush: "A new entity was found through the relationship
 * 'App\Entity\Node#parent'...". NodeParentDetachListener keeps the children
 * in sync with the database's ON DELETE SET NULL.
 */
final class NodeBatchDeleteTest extends WebTestCase
{
    use CreatesUsers;

    public function testBatchDeleteParentBeforeItsChildren(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('admin-batch-delete@example.test', ['admin']));

        $wayId = 'w'.bin2hex(random_bytes(4));

        // Two local nodes referencing the same OSM way, saved like the
        // frontend saves point observations: the parent row is created with
        // the first save and reused by the second.
        $ids = [];
        foreach (['first', 'second'] as $suffix) {
            $client->jsonRequest('POST', '/api/nodes', [
                'provider' => 'local',
                'providerNodeId' => 'batch-delete-'.$suffix.'-'.bin2hex(random_bytes(4)),
                'latitude' => 54.791,
                'longitude' => 9.437,
                'tags' => [],
                'parent' => [
                    'providerNodeId' => $wayId,
                    'latitude' => 54.7915,
                    'longitude' => 9.4375,
                ],
            ]);
            self::assertResponseIsSuccessful();

            $saved = json_decode($client->getResponse()->getContent(), true);
            $ids[] = $saved['id'];
            $parentId = $saved['parentIds'][0] ?? null;
        }

        self::assertNotNull($parentId, 'the first save creates the parent node');

        $this->batchDelete($client, [$parentId, ...$ids]);

        // A failed batch delete answers 500; the success path redirects
        // back to the index page.
        self::assertResponseRedirects('/admin/node');

        $repository = static::getContainer()->get('doctrine')->getRepository(Node::class);
        foreach ([$parentId, ...$ids] as $id) {
            self::assertNull($repository->find($id));
        }
    }

    public function testSingleDeleteDetachesChildren(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('admin-single-delete@example.test', ['admin']));

        $wayId = 'w'.bin2hex(random_bytes(4));
        $childIds = [];
        foreach (['first', 'second'] as $suffix) {
            $client->jsonRequest('POST', '/api/nodes', [
                'provider' => 'local',
                'providerNodeId' => 'single-delete-'.$suffix.'-'.bin2hex(random_bytes(4)),
                'latitude' => 54.791,
                'longitude' => 9.437,
                'tags' => [],
                'parent' => [
                    'providerNodeId' => $wayId,
                    'latitude' => 54.7915,
                    'longitude' => 9.4375,
                ],
            ]);
            self::assertResponseIsSuccessful();

            $saved = json_decode($client->getResponse()->getContent(), true);
            $childIds[] = $saved['id'];
            $parentId = $saved['parentIds'][0] ?? null;
        }
        self::assertNotNull($parentId);

        // Start a session so the CSRF token manager can issue tokens.
        $client->request('GET', '/admin/node');
        self::assertResponseIsSuccessful();

        $token = $this->csrfToken($client, 'ea-delete-'.NodeCrudController::class);
        $client->request('POST', '/admin/node/'.$parentId.'/delete', ['token' => $token]);
        self::assertResponseRedirects();

        // The children survive without a parent, like the database's
        // ON DELETE SET NULL keeps them.
        $repository = static::getContainer()->get('doctrine')->getRepository(Node::class);
        self::assertNull($repository->find($parentId));
        foreach ($childIds as $childId) {
            $child = $repository->find($childId);
            self::assertNotNull($child);
            self::assertNull($child->getParent());
        }
    }

    private function batchDelete(KernelBrowser $client, array $entityIds): void
    {
        // Start a session so the CSRF token manager can issue tokens.
        $client->request('GET', '/admin/node');
        self::assertResponseIsSuccessful();

        $fqcn = Node::class;
        $client->request('POST', '/admin/node/batch-delete', [
            'batchActionName' => 'batchDelete',
            'batchActionEntityIds' => array_map('strval', $entityIds),
            'entityFqcn' => $fqcn,
            'batchActionCsrfToken' => $this->csrfToken($client, 'ea-batch-action-batchDelete-'.$fqcn),
        ]);
    }

    private function csrfToken(KernelBrowser $client, string $tokenId): string
    {
        $request = $client->getRequest();
        $requestStack = $client->getContainer()->get('request_stack');
        $requestStack->push($request);
        try {
            return $client->getContainer()->get('security.csrf.token_manager')
                ->getToken($tokenId)->getValue();
        } finally {
            $requestStack->pop();
        }
    }
}
