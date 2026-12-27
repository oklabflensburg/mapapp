<?php

namespace App\Tests\Controller;

use App\Entity\RoutePreferenceTag;
use App\Entity\User;
use App\Entity\UserTagPriority;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class TagPriorityControllerTest extends WebTestCase
{
    use CreatesUsers;

    private function loginPlainUser(KernelBrowser $client, string $email): User
    {
        $user = $this->createUser($email, []);
        $client->loginUser($user);

        return $user;
    }

    public function testAnonymousRequestsAreRejected(): void
    {
        $client = static::createClient();

        $client->request('GET', '/api/tag-priorities');
        self::assertResponseStatusCodeSame(401);

        $client->jsonRequest('PUT', '/api/tag-priorities', ['priorities' => ['stairs' => 'avoid']]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testSaveAndGetRoundTrip(): void
    {
        $client = static::createClient();
        $this->loginPlainUser($client, 'priorities@example.test');

        $client->jsonRequest('PUT', '/api/tag-priorities', ['priorities' => ['stairs' => 'try_to_avoid'], 'values' => ['aspect.sidewalk-wide' => '<100']]);

        self::assertResponseIsSuccessful();
        self::assertSame(['priorities' => ['stairs' => 'try_to_avoid', 'toilets' => 'neutral', 'aspect.steps-count' => 'neutral', 'aspect.steps-high' => 'neutral', 'aspect.steps-narrow' => 'neutral', 'aspect.ramp-width' => 'neutral', 'aspect.ramp-gradient' => 'neutral', 'aspect.incline-steep' => 'neutral', 'aspect.sidewalk-wide' => 'neutral', 'aspect.kerb-high' => 'neutral'], 'values' => ['aspect.sidewalk-wide' => '<100']], json_decode((string) $client->getResponse()->getContent(), true));

        $client->request('GET', '/api/tag-priorities');
        self::assertResponseIsSuccessful();
        self::assertSame(['priorities' => ['stairs' => 'try_to_avoid', 'toilets' => 'neutral', 'aspect.steps-count' => 'neutral', 'aspect.steps-high' => 'neutral', 'aspect.steps-narrow' => 'neutral', 'aspect.ramp-width' => 'neutral', 'aspect.ramp-gradient' => 'neutral', 'aspect.incline-steep' => 'neutral', 'aspect.sidewalk-wide' => 'neutral', 'aspect.kerb-high' => 'neutral'], 'values' => ['aspect.sidewalk-wide' => '<100']], json_decode((string) $client->getResponse()->getContent(), true));

        // Saving again updates the stored priority instead of duplicating it.
        $client->jsonRequest('PUT', '/api/tag-priorities', ['priorities' => ['stairs' => 'strongly_prefer'], 'values' => ['aspect.sidewalk-wide' => '<100']]);
        self::assertResponseIsSuccessful();
        self::assertSame(['priorities' => ['stairs' => 'strongly_prefer', 'toilets' => 'neutral', 'aspect.steps-count' => 'neutral', 'aspect.steps-high' => 'neutral', 'aspect.steps-narrow' => 'neutral', 'aspect.ramp-width' => 'neutral', 'aspect.ramp-gradient' => 'neutral', 'aspect.incline-steep' => 'neutral', 'aspect.sidewalk-wide' => 'neutral', 'aspect.kerb-high' => 'neutral'], 'values' => ['aspect.sidewalk-wide' => '<100']], json_decode((string) $client->getResponse()->getContent(), true));
    }

    public function testNeutralPriorityIsTheDefaultAndRemovesStoredPreferences(): void
    {
        $client = static::createClient();
        $user = $this->loginPlainUser($client, 'neutral-priorities@example.test');

        $client->request('GET', '/api/tag-priorities');
        self::assertResponseIsSuccessful();
        self::assertSame(['priorities' => ['stairs' => 'neutral', 'toilets' => 'neutral', 'aspect.steps-count' => 'neutral', 'aspect.steps-high' => 'neutral', 'aspect.steps-narrow' => 'neutral', 'aspect.ramp-width' => 'neutral', 'aspect.ramp-gradient' => 'neutral', 'aspect.incline-steep' => 'neutral', 'aspect.sidewalk-wide' => 'neutral', 'aspect.kerb-high' => 'neutral'], 'values' => []], json_decode((string) $client->getResponse()->getContent(), true));

        $client->jsonRequest('PUT', '/api/tag-priorities', ['priorities' => ['stairs' => 'prefer']]);
        self::assertResponseIsSuccessful();

        $client->jsonRequest('PUT', '/api/tag-priorities', ['priorities' => ['stairs' => 'neutral']]);
        self::assertResponseIsSuccessful();

        $repository = static::getContainer()->get('doctrine')->getRepository(UserTagPriority::class);
        self::assertSame([], $repository->findAllForUser($user));
    }

    public function testSelectedValueSurvivesANeutralPriority(): void
    {
        $client = static::createClient();
        $user = $this->loginPlainUser($client, 'value-neutral@example.test');

        $client->jsonRequest('PUT', '/api/tag-priorities', ['priorities' => ['aspect.sidewalk-wide' => 'prefer'], 'values' => ['aspect.sidewalk-wide' => '<150']]);
        self::assertResponseIsSuccessful();

        // A neutral level without a value would drop the row; keeping the
        // value keeps it, so switching back remembers the choice.
        $client->jsonRequest('PUT', '/api/tag-priorities', ['priorities' => ['aspect.sidewalk-wide' => 'neutral'], 'values' => ['aspect.sidewalk-wide' => '<150']]);
        self::assertResponseIsSuccessful();
        self::assertSame(['priorities' => ['stairs' => 'neutral', 'toilets' => 'neutral', 'aspect.steps-count' => 'neutral', 'aspect.steps-high' => 'neutral', 'aspect.steps-narrow' => 'neutral', 'aspect.ramp-width' => 'neutral', 'aspect.ramp-gradient' => 'neutral', 'aspect.incline-steep' => 'neutral', 'aspect.sidewalk-wide' => 'neutral', 'aspect.kerb-high' => 'neutral'], 'values' => ['aspect.sidewalk-wide' => '<150']], json_decode((string) $client->getResponse()->getContent(), true));

        $repository = static::getContainer()->get('doctrine')->getRepository(UserTagPriority::class);
        $rows = $repository->findAllForUser($user);
        self::assertCount(1, $rows);
        self::assertSame('<150', $rows[0]->getValue());
    }

    public function testValuesOutsideThePreferenceOptionsAreIgnored(): void
    {
        $client = static::createClient();
        $user = $this->loginPlainUser($client, 'value-outside@example.test');

        $client->jsonRequest('PUT', '/api/tag-priorities', ['priorities' => ['stairs' => 'avoid'], 'values' => ['aspect.sidewalk-wide' => '>999', 'stairs' => 'whatever']]);

        self::assertResponseIsSuccessful();
        self::assertSame(['priorities' => ['stairs' => 'avoid', 'toilets' => 'neutral', 'aspect.steps-count' => 'neutral', 'aspect.steps-high' => 'neutral', 'aspect.steps-narrow' => 'neutral', 'aspect.ramp-width' => 'neutral', 'aspect.ramp-gradient' => 'neutral', 'aspect.incline-steep' => 'neutral', 'aspect.sidewalk-wide' => 'neutral', 'aspect.kerb-high' => 'neutral'], 'values' => []], json_decode((string) $client->getResponse()->getContent(), true));

        $repository = static::getContainer()->get('doctrine')->getRepository(UserTagPriority::class);
        $rows = $repository->findAllForUser($user);
        self::assertCount(1, $rows);
        self::assertNull($rows[0]->getValue());
    }

    public function testPrioritiesArePerUser(): void
    {
        $client = static::createClient();
        $this->loginPlainUser($client, 'owner-priorities@example.test');

        $client->jsonRequest('PUT', '/api/tag-priorities', ['priorities' => ['stairs' => 'avoid']]);
        self::assertResponseIsSuccessful();

        $this->loginPlainUser($client, 'other-priorities@example.test');
        $client->request('GET', '/api/tag-priorities');

        self::assertResponseIsSuccessful();
        self::assertSame(['priorities' => ['stairs' => 'neutral', 'toilets' => 'neutral', 'aspect.steps-count' => 'neutral', 'aspect.steps-high' => 'neutral', 'aspect.steps-narrow' => 'neutral', 'aspect.ramp-width' => 'neutral', 'aspect.ramp-gradient' => 'neutral', 'aspect.incline-steep' => 'neutral', 'aspect.sidewalk-wide' => 'neutral', 'aspect.kerb-high' => 'neutral'], 'values' => []], json_decode((string) $client->getResponse()->getContent(), true));
    }

    public function testInvalidLevelIsRejected(): void
    {
        $client = static::createClient();
        $this->loginPlainUser($client, 'invalid-priorities@example.test');

        $client->jsonRequest('PUT', '/api/tag-priorities', ['priorities' => ['stairs' => 'unknown_level']]);

        self::assertResponseStatusCodeSame(422);
    }

    public function testRoutePreferenceTagsEndpointIsPublicAndSorted(): void
    {
        $client = static::createClient();

        $tag = $this->exposeTag('benches');

        try {
            $client->request('GET', '/api/route-preference-tags');

            self::assertResponseIsSuccessful();
            $response = json_decode((string) $client->getResponse()->getContent(), true);
            $tags = $response['tags'];
            self::assertContains($tag, $tags);
            self::assertContains('stairs', $tags);
            self::assertContains('toilets', $tags);
            self::assertSame($tags, array_values($tags));
            self::assertSame($tags, array_map('strval', $tags));
            // Aspect preferences expose their selectable values with labels.
            $options = $response['valueOptions']['aspect.sidewalk-wide'];
            self::assertSame(['<80', '<100', '<150', '<200'], array_column($options, 'value'));
            // The preference's own labels overwrite the type attribute's.
            self::assertSame('kleiner als 80 cm', $options[0]['label']);
            self::assertSame('kleiner als 1 Meter', $options[1]['label']);
            // The incline preference lists its thresholds ascending.
            self::assertContains('aspect.incline-steep', $tags);
            $incline = $response['valueOptions']['aspect.incline-steep'];
            self::assertSame(['>2.5', '>5', '>7.5', '>10'], array_column($incline, 'value'));
            self::assertSame('2,5 %', $incline[0]['label']);
            self::assertSame('10 %', $incline[3]['label']);
            // Numeric count tokens become PHP integer keys internally; the
            // preference's labels must still overwrite the attribute's per
            // token, not get renumbered onto the wrong values.
            $steps = $response['valueOptions']['aspect.steps-count'];
            self::assertSame(['2', '3', '4', '>=5', '>=10'], array_column($steps, 'value'));
            self::assertSame('1 Stufe', $steps[0]['label']);
            self::assertSame('3 Stufen', $steps[2]['label']);
            self::assertSame('9 Stufen', $steps[4]['label']);
        } finally {
            $this->removeExposedTag($tag);
        }
    }

    public function testNewlyExposedTagCanBePrioritizedAndDisappearsWhenRemoved(): void
    {
        $client = static::createClient();
        $this->loginPlainUser($client, 'dynamic-priorities@example.test');

        $tag = $this->exposeTag('benches-'.bin2hex(random_bytes(4)));

        try {
            $client->request('GET', '/api/tag-priorities');
            self::assertResponseIsSuccessful();
            $priorities = json_decode((string) $client->getResponse()->getContent(), true)['priorities'];
            self::assertSame('neutral', $priorities[$tag]);

            $client->jsonRequest('PUT', '/api/tag-priorities', ['priorities' => [$tag => 'prefer']]);
            self::assertResponseIsSuccessful();

            $client->request('GET', '/api/tag-priorities');
            $priorities = json_decode((string) $client->getResponse()->getContent(), true)['priorities'];
            self::assertSame('prefer', $priorities[$tag]);
        } finally {
            $this->removeExposedTag($tag);
        }

        // Once the tag is no longer exposed, it leaves the priorities map
        // (the stored preference survives and revives if it returns).
        $client->request('GET', '/api/tag-priorities');
        self::assertResponseIsSuccessful();
        $priorities = json_decode((string) $client->getResponse()->getContent(), true)['priorities'];
        self::assertArrayNotHasKey($tag, $priorities);

        $this->exposeTag($tag);
        try {
            $client->request('GET', '/api/tag-priorities');
            $priorities = json_decode((string) $client->getResponse()->getContent(), true)['priorities'];
            self::assertSame('prefer', $priorities[$tag]);
        } finally {
            $this->removeExposedTag($tag);
        }
    }

    public function testPrioritiesForTagsThatAreNotExposedAreIgnored(): void
    {
        $client = static::createClient();
        $this->loginPlainUser($client, 'unknown-tag-priorities@example.test');

        $client->jsonRequest('PUT', '/api/tag-priorities', ['priorities' => ['not_a_setting' => 'avoid']]);

        self::assertResponseIsSuccessful();
        $priorities = json_decode((string) $client->getResponse()->getContent(), true)['priorities'];
        self::assertArrayNotHasKey('not_a_setting', $priorities);
    }

    private function exposeTag(string $tag): string
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $routePreferenceTag = new RoutePreferenceTag();
        $routePreferenceTag->setTag($tag);
        $entityManager->persist($routePreferenceTag);
        $entityManager->flush();

        return $tag;
    }

    private function removeExposedTag(string $tag): void
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $routePreferenceTag = $entityManager->getRepository(RoutePreferenceTag::class)->findOneBy(['tag' => $tag]);
        if ($routePreferenceTag !== null) {
            $entityManager->remove($routePreferenceTag);
            $entityManager->flush();
        }
    }
}
