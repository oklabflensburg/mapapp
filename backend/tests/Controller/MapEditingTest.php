<?php

namespace App\Tests\Controller;

use App\Entity\{NodeGroup, Node, NodeGroupTag};
use App\Service\{AspectCatalog, StreetPartAspects, Routing, WayObservationVocabulary, EditingVocabulary};
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class MapEditingTest extends WebTestCase
{
    use CreatesUsers;
    private array $groups = [];
    private array $nodes = [];
    private array $catalogPaths = [];

    protected function tearDown(): void
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        if (!$em->isOpen()) $em = static::getContainer()->get('doctrine')->resetManager();
        foreach ([NodeGroup::class => $this->groups, Node::class => $this->nodes] as $class => $ids) {
            foreach ($ids as $id) {
                if ($entry = $em->find($class, $id)) $em->remove($entry);
            }
            $em->flush();
        }
        foreach ($this->catalogPaths as $path) unlink($path);
        parent::tearDown();
    }

    /**
     * Creates one observation relation (specs/map-editing/observation-
     * relations/spec.md): its own member range plus exactly one tag.
     */
    private function createPart($client, array $tag, ?array $members = null): array
    {
        $suffix = bin2hex(random_bytes(6));
        $members ??= [['providerNodeId' => 'n'.$suffix.'1', 'latitude' => 54.791, 'longitude' => 9.437], ['providerNodeId' => 'n'.$suffix.'2', 'latitude' => 54.792, 'longitude' => 9.438]];
        $client->jsonRequest('POST', '/api/node-groups', ['members' => $members, 'tags' => [$tag]]);
        self::assertResponseStatusCodeSame(201);
        $part = json_decode($client->getResponse()->getContent(), true);
        $this->groups[] = $part['id'];
        foreach ($part['members'] as $member) $this->nodes[] = $member['id'];
        return $part;
    }

    /**
     * Installs a catalog with the vocabulary the behavior tests need (a
     * second type, a second aspect and preferences for both match modes),
     * so they keep their coverage whatever the production catalog offers.
     * The client must have reboot disabled and no request must have run.
     */
    private function installCatalog(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'aspect-catalog');
        $this->catalogPaths[] = $path;
        file_put_contents($path, json_encode([
            'types' => [
                ['name' => 'sidewalk', 'attributes' => [
                    ['key' => 'surface', 'kind' => 'enum', 'values' => ['asphalt', 'paving_stones', 'concrete']],
                    ['key' => 'kerb', 'kind' => 'range', 'values' => ['0', '0-1', '1-2', '2-3', '3-4', '4-5', '>5']],
                ]],
                ['name' => 'roadway', 'attributes' => [
                    ['key' => 'surface', 'kind' => 'enum', 'values' => ['asphalt', 'paving_stones', 'concrete']],
                ]],
            ],
            'preferences' => [
                ['key' => 'aspect.sidewalk-asphalt', 'label' => 'Sidewalk with asphalt surface', 'type' => 'sidewalk', 'aspect' => 'surface', 'values' => ['asphalt', 'concrete'], 'match' => 'no_alternative'],
                ['key' => 'aspect.sidewalk-paving-stones', 'label' => 'Sidewalk with paving stones', 'type' => 'sidewalk', 'aspect' => 'surface', 'values' => ['paving_stones'], 'match' => 'no_alternative'],
            ],
        ]));
        static::getContainer()->set(AspectCatalog::class, new AspectCatalog($path, new \Psr\Log\NullLogger()));
    }

    public function testOneObservationPerRelationVisibilityModerationAndRouting(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('structured-editor@example.test', ['editor']));
        $members = [['providerNodeId' => 'n'.bin2hex(random_bytes(4)).'1', 'latitude' => 54.791, 'longitude' => 9.437], ['providerNodeId' => 'n'.bin2hex(random_bytes(4)).'2', 'latitude' => 54.792, 'longitude' => 9.438]];

        // Two observations for the same picked range create two relations.
        $narrow = $this->createPart($client, ['key' => 'sidewalk.left.width', 'value' => '<80'], $members);
        $wider = $this->createPart($client, ['key' => 'sidewalk.right.width', 'value' => '<100'], $members);
        self::assertNotSame($narrow['id'], $wider['id']);
        self::assertSame([['key' => 'sidewalk.left.width', 'value' => '<80']], $narrow['observations']);
        self::assertSame(array_column($members, 'providerNodeId'), array_column($narrow['members'], 'providerNodeId'));

        $preference = 'aspect.sidewalk-wide';
        self::assertSame([], static::getContainer()->get(StreetPartAspects::class)->routingAreas([$preference]));

        // Pending observation relations are only visible to their creator.
        $client->loginUser($this->createUser('structured-other@example.test', ['editor']));
        $client->request('GET', '/api/node-groups');
        self::assertNotContains($wider['id'], array_column(json_decode($client->getResponse()->getContent(), true), 'id'));

        // The review queue lists the pending observation; approving it
        // publishes exactly that observation.
        $client->loginUser($this->createUser('structured-admin@example.test', ['admin']), 'admin');
        $em = static::getContainer()->get('doctrine')->getManager();
        $group = $em->find(NodeGroup::class, $narrow['id']);
        $approvedId = null;
        foreach ($group->getGroupTags() as $entry) {
            if ($entry->getTag()->getKey() === 'sidewalk.left.width') $approvedId = $entry->getId();
        }
        $url = static::getContainer()->get('EasyCorp\\Bundle\\EasyAdminBundle\\Router\\AdminUrlGenerator')->setController(\App\Controller\Admin\PendingRelationObservationCrudController::class)->setAction('edit')->setEntityId($narrow['id'])->generateUrl();
        $crawler = $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[action="/admin/node-group-tag/'.$approvedId.'/approve"]')->selectButton('Approve')->form();
        $client->submit($form);
        self::assertResponseRedirects();
        $areas = static::getContainer()->get(StreetPartAspects::class)->routingAreas([$preference]);
        self::assertContains($narrow['id'], array_column($areas[$preference], 'id'));
        $routing = static::getContainer()->get(Routing::class);
        $model = $routing->customModelFor([$preference => 'prefer'], [], [], $areas);
        self::assertStringStartsWith('!in_', $model['priority'][0]['if']);
        $avoid = $routing->customModelFor([$preference => 'avoid'], [], [], $areas);
        self::assertGreaterThan(0, (float) $avoid['priority'][0]['multiply_by']);
        self::assertLessThan(1, (float) $avoid['priority'][0]['multiply_by']);

        // Anonymous visitors see the approved observation, but the other
        // editor's still-pending observation stays invisible.
        $client->request('POST', '/api/logout');
        $client->request('GET', '/api/node-groups');
        $all = json_decode($client->getResponse()->getContent(), true);
        $published = array_column($all, null, 'id')[$narrow['id']] ?? null;
        self::assertNotNull($published);
        self::assertSame([['key' => 'sidewalk.left.width', 'value' => '<80']], $published['tags']);
        self::assertSame([], $published['observations']);
        self::assertNotContains($wider['id'], array_column($all, 'id'));

        // Approval freezes the observation relation for editors; the value
        // cannot be edited anymore. The pending observation can still be
        // edited by its creator.
        $client->loginUser($this->createUser('structured-editor@example.test', ['editor']));
        $client->jsonRequest('POST', '/api/node-groups', ['id' => $narrow['id'], 'tags' => [['key' => 'sidewalk.left.width', 'value' => '<100']]]);
        self::assertResponseStatusCodeSame(422);
        $client->jsonRequest('POST', '/api/node-groups', ['id' => $wider['id'], 'tags' => [['key' => 'sidewalk.right.width', 'value' => '<150']]]);
        self::assertResponseIsSuccessful();
        self::assertSame([['key' => 'sidewalk.right.width', 'value' => '<150']], json_decode($client->getResponse()->getContent(), true)['observations']);
        $client->jsonRequest('PUT', '/api/tag-priorities', ['priorities' => [$preference => 'prefer']]);
        self::assertResponseIsSuccessful();
        $client->request('GET', '/api/tag-priorities');
        self::assertSame('prefer', json_decode($client->getResponse()->getContent(), true)['priorities'][$preference]);
    }

    public function testRoutingMatchesOnlyWithinTheObservationRangeAndAspect(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->installCatalog();
        $client->loginUser($this->createUser('structured-routing-admin@example.test', ['admin']));
        $match = $this->createPart($client, ['key' => 'sidewalk.left.surface', 'value' => 'asphalt']);
        $missOtherType = $this->createPart($client, ['key' => 'roadway.left.surface', 'value' => 'asphalt']);
        $missOtherAspect = $this->createPart($client, ['key' => 'sidewalk.left.kerb', 'value' => '2-3']);
        $em = static::getContainer()->get('doctrine')->getManager();
        foreach ([$match['id'], $missOtherType['id'], $missOtherAspect['id']] as $id) {
            foreach ($em->find(NodeGroup::class, $id)->getGroupTags() as $entry) $entry->setApproved(true);
        }
        $em->flush();
        $areas = static::getContainer()->get(StreetPartAspects::class)->routingAreas(['aspect.sidewalk-asphalt']);
        $ids = array_column($areas['aspect.sidewalk-asphalt'], 'id');
        self::assertContains($match['id'], $ids);
        self::assertNotContains($missOtherType['id'], $ids);
        // An unobserved aspect never acts as an alternative: a sidewalk
        // without any surface observation still matches the preference.
        self::assertContains($missOtherAspect['id'], $ids);
    }

    public function testSelectedRangeValueMatchesTheThresholdAndBelow(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('structured-range-value-admin@example.test', ['admin']));
        $narrow = $this->createPart($client, ['key' => 'sidewalk.left.width', 'value' => '<80']);
        $medium = $this->createPart($client, ['key' => 'sidewalk.left.width', 'value' => '<100']);
        $wide = $this->createPart($client, ['key' => 'sidewalk.left.width', 'value' => '<200']);
        $em = static::getContainer()->get('doctrine')->getManager();
        foreach ([$narrow['id'], $medium['id'], $wide['id']] as $id) {
            foreach ($em->find(NodeGroup::class, $id)->getGroupTags() as $entry) $entry->setApproved(true);
        }
        $em->flush();

        $aspects = static::getContainer()->get(StreetPartAspects::class);
        $ids = static fn (array $selected = []): array => array_column($aspects->routingAreas(['aspect.sidewalk-wide'], $selected)['aspect.sidewalk-wide'] ?? [], 'id');
        // Without a selection every configured value matches.
        self::assertCount(3, $ids());
        self::assertContains($narrow['id'], $ids());
        self::assertContains($medium['id'], $ids());
        self::assertContains($wide['id'], $ids());
        // A "<150" threshold covers every token at or before it: parts
        // observed "<80" and "<100" are guaranteed narrower than 1.5 m
        // too; "<200" is not.
        $below150 = $ids(['aspect.sidewalk-wide' => '<150']);
        self::assertContains($narrow['id'], $below150);
        self::assertContains($medium['id'], $below150);
        self::assertNotContains($wide['id'], $below150);
        self::assertSame([$narrow['id']], $ids(['aspect.sidewalk-wide' => '<80']));
        // A selection outside the preference's values is ignored.
        self::assertCount(3, $ids(['aspect.sidewalk-wide' => '<999']));
    }

    public function testAWiderSidewalkOnTheOtherSideExemptsTheNarrowWidthCorridor(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('structured-width-alternative-admin@example.test', ['admin']));
        // One relation observes the left sidewalk as narrower than 80 cm,
        // another covers the same section with a right sidewalk of
        // 1.5-2 m width: the section offers a comfortable side, so an
        // "avoid smaller than 80 cm" rating must not penalize it.
        $suffix = bin2hex(random_bytes(4));
        $members = [['providerNodeId' => 'n'.$suffix.'1', 'latitude' => 54.791, 'longitude' => 9.437], ['providerNodeId' => 'n'.$suffix.'2', 'latitude' => 54.792, 'longitude' => 9.438]];
        $narrow = $this->createPart($client, ['key' => 'sidewalk.left.width', 'value' => '<80'], $members);
        $wide = $this->createPart($client, ['key' => 'sidewalk.right.width', 'value' => '<200'], $members);
        $em = static::getContainer()->get('doctrine')->getManager();
        foreach ([$narrow['id'], $wide['id']] as $id) {
            foreach ($em->find(NodeGroup::class, $id)->getGroupTags() as $entry) $entry->setApproved(true);
        }
        $em->flush();

        // The wider side's corridor covers the narrow one entirely: nothing
        // remains, so the preference produces no area and no custom model
        // statement at all.
        $aspects = static::getContainer()->get(StreetPartAspects::class);
        $areas = $aspects->routingAreas(['aspect.sidewalk-wide'], ['aspect.sidewalk-wide' => '<80']);
        self::assertSame([], $areas);
        self::assertNull(static::getContainer()->get(Routing::class)->customModelFor(['aspect.sidewalk-wide' => 'avoid'], [], [], $areas));

        // A threshold both sides fall under (both are narrower than 2 m)
        // still penalizes the section, on the stretch either side covers.
        $below200 = array_column($aspects->routingAreas(['aspect.sidewalk-wide'], ['aspect.sidewalk-wide' => '<200'])['aspect.sidewalk-wide'], 'id');
        self::assertContains($narrow['id'], $below200);
        self::assertContains($wide['id'], $below200);

        // Without the alternative observation the narrow corridor matches
        // again: a section whose only observed sidewalk is too narrow has
        // no comfortable side to offer.
        foreach ($em->find(NodeGroup::class, $wide['id'])->getGroupTags() as $entry) $entry->setApproved(false);
        $em->flush();
        self::assertSame([$narrow['id']], array_column($aspects->routingAreas(['aspect.sidewalk-wide'], ['aspect.sidewalk-wide' => '<80'])['aspect.sidewalk-wide'], 'id'));
    }

    public function testKerbHeightPreferenceMatchesAnyHighKerbRegardlessOfAlternatives(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('kerb-height-admin@example.test', ['admin']));
        // The kerb's height is a nested aspect of the sidewalk element:
        // one relation observes a kerb of 5 to 10 cm on the left sidewalk,
        // another a low one of up to 5 cm on the right of the same section:
        // unlike a sidewalk width, a low kerb elsewhere does not make the
        // high one passable, so an avoid rating at the "bis 10cm" threshold
        // must penalize the section despite the comfortable right-side kerb.
        $suffix = bin2hex(random_bytes(4));
        $members = [['providerNodeId' => 'n'.$suffix.'1', 'latitude' => 54.791, 'longitude' => 9.437], ['providerNodeId' => 'n'.$suffix.'2', 'latitude' => 54.792, 'longitude' => 9.438]];
        $high = $this->createPart($client, ['key' => 'sidewalk.left.kerb.height', 'value' => '<10'], $members);
        $low = $this->createPart($client, ['key' => 'sidewalk.right.kerb.height', 'value' => '<5'], $members);
        $em = static::getContainer()->get('doctrine')->getManager();
        foreach ([$high['id'], $low['id']] as $id) {
            foreach ($em->find(NodeGroup::class, $id)->getGroupTags() as $entry) $entry->setApproved(true);
        }
        $em->flush();

        // The "bis 10cm" threshold (any_element) matches only the 5-10 cm
        // kerb; the low kerb on the other side neither exempts the section
        // nor matches the threshold itself.
        $aspects = static::getContainer()->get(StreetPartAspects::class);
        $areas = $aspects->routingAreas(['aspect.kerb-high'], ['aspect.kerb-high' => '<10']);
        self::assertSame([$high['id']], array_column($areas['aspect.kerb-high'], 'id'));

        // Without a threshold selection the preference matches every
        // observed kerb, whatever its height.
        $any = $aspects->routingAreas(['aspect.kerb-high'])['aspect.kerb-high'];
        self::assertContains($high['id'], array_column($any, 'id'));
        self::assertContains($low['id'], array_column($any, 'id'));

        // A pending observation never matches; approving it is what makes
        // the corridor count.
        foreach ($em->find(NodeGroup::class, $high['id'])->getGroupTags() as $entry) $entry->setApproved(false);
        $em->flush();
        self::assertSame([$low['id']], array_column($aspects->routingAreas(['aspect.kerb-high'])['aspect.kerb-high'], 'id'));
    }

    public function testInclinePreferenceMatchesCorridorsSteeperThanTheSelectedThreshold(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('incline-steep-admin@example.test', ['admin']));
        // Incline describes the way itself (`sides: false`), so its keys
        // carry no element side: incline.gradient, not incline.center.gradient.
        $client->jsonRequest('POST', '/api/node-groups', ['members' => [['providerNodeId' => 'n-'.bin2hex(random_bytes(4)), 'latitude' => 54.791, 'longitude' => 9.437], ['providerNodeId' => 'n-'.bin2hex(random_bytes(4)), 'latitude' => 54.792, 'longitude' => 9.438]], 'tags' => [['key' => 'incline.center.gradient', 'value' => '>7.5']]]);
        self::assertResponseStatusCodeSame(422);
        $client->jsonRequest('POST', '/api/node-groups', ['members' => [['providerNodeId' => 'n-'.bin2hex(random_bytes(4)), 'latitude' => 54.791, 'longitude' => 9.437], ['providerNodeId' => 'n-'.bin2hex(random_bytes(4)), 'latitude' => 54.792, 'longitude' => 9.438]], 'tags' => [['key' => 'incline.gradient', 'value' => 'bogus']]]);
        self::assertResponseStatusCodeSame(422);
        // Three sections observed along their range: a steep stretch at
        // 7.5-10 %, a gentle one at 2.5-5 % and a practically flat one.
        $steep = $this->createPart($client, ['key' => 'incline.gradient', 'value' => '>7.5']);
        $gentle = $this->createPart($client, ['key' => 'incline.gradient', 'value' => '>2.5']);
        $flat = $this->createPart($client, ['key' => 'incline.gradient', 'value' => '0']);
        $em = static::getContainer()->get('doctrine')->getManager();
        foreach ([$steep['id'], $gentle['id'], $flat['id']] as $id) {
            foreach ($em->find(NodeGroup::class, $id)->getGroupTags() as $entry) $entry->setApproved(true);
        }
        $em->flush();

        $aspects = static::getContainer()->get(StreetPartAspects::class);
        $ids = static fn (array $selected = []): array => array_column($aspects->routingAreas(['aspect.incline-steep'], $selected)['aspect.incline-steep'] ?? [], 'id');

        // "Steigung von mehr als 10 %": nothing observed is that steep.
        self::assertSame([], $ids(['aspect.incline-steep' => '>10']));
        // "mehr als 7,5 %": the selected threshold and every steeper one,
        // here only the 7.5-10 % corridor.
        self::assertSame([$steep['id']], $ids(['aspect.incline-steep' => '>7.5']));
        // "mehr als 2,5 %": the steep and the gentle corridor; a flat way is
        // never steep.
        $steeper = $ids(['aspect.incline-steep' => '>2.5']);
        self::assertContains($steep['id'], $steeper);
        self::assertContains($gentle['id'], $steeper);
        self::assertNotContains($flat['id'], $steeper);
        // Without a threshold the preference matches every observed
        // gradient above the flattest bucket, which is never steep.
        $any = $ids();
        self::assertContains($steep['id'], $any);
        self::assertContains($gentle['id'], $any);
        self::assertNotContains($flat['id'], $any);
    }

    public function testStepsPreferenceMatchesCorridorsWithMoreStepsThanTheSelectedThreshold(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('steps-count-admin@example.test', ['admin']));
        // Steps describe the way itself (`sides: false`), so its keys carry
        // no element side, and its aspects use the OSM names: step_count,
        // step.height (OSM draft step:height) and width.
        $client->jsonRequest('POST', '/api/node-groups', ['members' => [['providerNodeId' => 'n-'.bin2hex(random_bytes(4)), 'latitude' => 54.791, 'longitude' => 9.437], ['providerNodeId' => 'n-'.bin2hex(random_bytes(4)), 'latitude' => 54.792, 'longitude' => 9.438]], 'tags' => [['key' => 'steps.left.step_count', 'value' => '>10']]]);
        self::assertResponseStatusCodeSame(422);
        $client->jsonRequest('POST', '/api/node-groups', ['members' => [['providerNodeId' => 'n-'.bin2hex(random_bytes(4)), 'latitude' => 54.791, 'longitude' => 9.437], ['providerNodeId' => 'n-'.bin2hex(random_bytes(4)), 'latitude' => 54.792, 'longitude' => 9.438]], 'tags' => [['key' => 'steps.step_count', 'value' => 'bogus']]]);
        self::assertResponseStatusCodeSame(422);
        // The other aspects save under their whole-way shape, too.
        $this->createPart($client, ['key' => 'steps.step.height', 'value' => '>15']);
        $this->createPart($client, ['key' => 'steps.width', 'value' => '<100']);
        // Three stairways observed along their range: a long one with 10 or
        // more steps, one with exactly 2 steps and a single step.
        $long = $this->createPart($client, ['key' => 'steps.step_count', 'value' => '>=10']);
        $medium = $this->createPart($client, ['key' => 'steps.step_count', 'value' => '2']);
        $short = $this->createPart($client, ['key' => 'steps.step_count', 'value' => '1']);
        $em = static::getContainer()->get('doctrine')->getManager();
        foreach ([$long['id'], $medium['id'], $short['id']] as $id) {
            foreach ($em->find(NodeGroup::class, $id)->getGroupTags() as $entry) $entry->setApproved(true);
        }
        $em->flush();

        $aspects = static::getContainer()->get(StreetPartAspects::class);
        $ids = static fn (array $selected = []): array => array_column($aspects->routingAreas(['aspect.steps-count'], $selected)['aspect.steps-count'] ?? [], 'id');

        // "Anzahl der Stufen von mehr als 9": only the long stairway.
        self::assertSame([$long['id']], $ids(['aspect.steps-count' => '>=10']));
        // "mehr als 1 Stufe" (the "2" bucket and every longer one): the
        // exact-count and the long corridor, never a single step.
        $longer = $ids(['aspect.steps-count' => '2']);
        self::assertContains($long['id'], $longer);
        self::assertContains($medium['id'], $longer);
        self::assertNotContains($short['id'], $longer);
        // Without a threshold every observed count above a single step
        // matches; a single step is never "many steps".
        $any = $ids();
        self::assertContains($long['id'], $any);
        self::assertContains($medium['id'], $any);
        self::assertNotContains($short['id'], $any);
    }

    public function testRatedRampPreferencesExemptStairsCorridors(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('steps-ramp-admin@example.test', ['admin']));
        // One stairway of two steps, with a wheelchair ramp observed along
        // the same range: at least 80 cm wide and up to 5 % steep.
        $members = [['providerNodeId' => 'n-'.bin2hex(random_bytes(4)), 'latitude' => 54.791, 'longitude' => 9.437], ['providerNodeId' => 'n-'.bin2hex(random_bytes(4)), 'latitude' => 54.795, 'longitude' => 9.441]];
        $stairs = $this->createPart($client, ['key' => 'steps.step_count', 'value' => '2'], $members);
        $width = $this->createPart($client, ['key' => 'steps.ramp.width', 'value' => '>=80'], $members);
        $gradient = $this->createPart($client, ['key' => 'steps.ramp.gradient', 'value' => '<5'], $members);
        $em = static::getContainer()->get('doctrine')->getManager();
        foreach ([$stairs['id'], $width['id'], $gradient['id']] as $id) {
            foreach ($em->find(NodeGroup::class, $id)->getGroupTags() as $entry) $entry->setApproved(true);
        }
        $em->flush();

        $aspects = static::getContainer()->get(StreetPartAspects::class);
        $stairsIds = static fn (array $keys, array $selected = []): array => array_column($aspects->routingAreas($keys, $selected)['aspect.steps-count'] ?? [], 'id');

        // Without a rated ramp preference the stairway is avoided.
        self::assertSame([$stairs['id']], $stairsIds(['aspect.steps-count'], ['aspect.steps-count' => '2']));
        // A rated width condition alone lifts the avoidance along the
        // ranges its adequate observations reach — here the whole stairway.
        self::assertSame([], $stairsIds(['aspect.steps-count', 'aspect.ramp-width'], ['aspect.steps-count' => '2', 'aspect.ramp-width' => '>=80']));
        // Both rated conditions intersect (AND): the ramp is at least 80 cm
        // wide and up to 5 % steep over the same stretch, so nothing of the
        // stairway remains to avoid.
        self::assertSame([], $stairsIds(['aspect.steps-count', 'aspect.ramp-width', 'aspect.ramp-gradient'], ['aspect.steps-count' => '2', 'aspect.ramp-width' => '>=80', 'aspect.ramp-gradient' => '<5']));
    }

    public function testRampExemptionRequiresAdequateObservationsAlongTheStretch(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('steps-ramp-partial-admin@example.test', ['admin']));
        // A long stairway of two steps, with an adequate ramp observed only
        // over its middle stretch.
        $stairs = $this->createPart($client, ['key' => 'steps.step_count', 'value' => '2'], [
            ['providerNodeId' => 'n-'.bin2hex(random_bytes(4)), 'latitude' => 54.790, 'longitude' => 9.436],
            ['providerNodeId' => 'n-'.bin2hex(random_bytes(4)), 'latitude' => 54.794, 'longitude' => 9.440],
        ]);
        $middle = [
            ['providerNodeId' => 'n-'.bin2hex(random_bytes(4)), 'latitude' => 54.791, 'longitude' => 9.437],
            ['providerNodeId' => 'n-'.bin2hex(random_bytes(4)), 'latitude' => 54.793, 'longitude' => 9.439],
        ];
        $width = $this->createPart($client, ['key' => 'steps.ramp.width', 'value' => '>=100'], $middle);
        $gradient = $this->createPart($client, ['key' => 'steps.ramp.gradient', 'value' => '<2.5'], $middle);
        // A second stairway, far from the first, whose observed ramp is too
        // narrow: no adequate width observation reaches it, so the condition
        // exempts nothing there.
        $members = [['providerNodeId' => 'n-'.bin2hex(random_bytes(4)), 'latitude' => 54.600, 'longitude' => 9.200], ['providerNodeId' => 'n-'.bin2hex(random_bytes(4)), 'latitude' => 54.605, 'longitude' => 9.210]];
        $narrowRampStairs = $this->createPart($client, ['key' => 'steps.step_count', 'value' => '2'], $members);
        $narrowRamp = $this->createPart($client, ['key' => 'steps.ramp.width', 'value' => '<80'], $members);
        $em = static::getContainer()->get('doctrine')->getManager();
        foreach ([$stairs['id'], $width['id'], $gradient['id'], $narrowRampStairs['id'], $narrowRamp['id']] as $id) {
            foreach ($em->find(NodeGroup::class, $id)->getGroupTags() as $entry) $entry->setApproved(true);
        }
        $em->flush();

        $aspects = static::getContainer()->get(StreetPartAspects::class);
        $keys = ['aspect.steps-count', 'aspect.ramp-width', 'aspect.ramp-gradient'];
        $selected = ['aspect.steps-count' => '2', 'aspect.ramp-width' => '>=80', 'aspect.ramp-gradient' => '<5'];

        $areas = $aspects->routingAreas($keys, $selected)['aspect.steps-count'];
        $partial = array_values(array_filter($areas, static fn (array $area): bool => $area['id'] === $stairs['id']));
        $narrow = array_values(array_filter($areas, static fn (array $area): bool => $area['id'] === $narrowRampStairs['id']));
        // The middle stretch is exempt: the remaining avoid area keeps the
        // stairway's ends and carries the ramp's stretch as a hole (one
        // interior ring besides the outer one).
        self::assertCount(2, $partial[0]['area']['coordinates']);
        // The stairway with only a too-narrow ramp observation keeps its
        // full, unclipped corridor: inadequate or unknown values never exempt.
        self::assertCount(1, $narrow[0]['area']['coordinates']);
    }

    public function testSelectedEnumValueMatchesOnlyTheChosenValue(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->installCatalog();
        $client->loginUser($this->createUser('structured-enum-value-admin@example.test', ['admin']));
        $asphalt = $this->createPart($client, ['key' => 'sidewalk.left.surface', 'value' => 'asphalt']);
        $concrete = $this->createPart($client, ['key' => 'sidewalk.left.surface', 'value' => 'concrete']);
        $em = static::getContainer()->get('doctrine')->getManager();
        foreach ([$asphalt['id'], $concrete['id']] as $id) {
            foreach ($em->find(NodeGroup::class, $id)->getGroupTags() as $entry) $entry->setApproved(true);
        }
        $em->flush();

        $aspects = static::getContainer()->get(StreetPartAspects::class);
        $ids = static fn (array $selected = []): array => array_column($aspects->routingAreas(['aspect.sidewalk-asphalt'], $selected)['aspect.sidewalk-asphalt'] ?? [], 'id');
        // Without a selection every configured value matches.
        self::assertCount(2, $ids());
        self::assertContains($asphalt['id'], $ids());
        self::assertContains($concrete['id'], $ids());
        // An enum selection matches only the chosen value, not any other.
        self::assertSame([$concrete['id']], $ids(['aspect.sidewalk-asphalt' => 'concrete']));
        self::assertSame([$asphalt['id']], $ids(['aspect.sidewalk-asphalt' => 'asphalt']));
    }

    public function testSurfacePreferenceMatchesTheSingleObservedValue(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->installCatalog();
        $client->loginUser($this->createUser('structured-surface-admin@example.test', ['admin']));
        $preference = 'aspect.sidewalk-paving-stones';
        $onlyPaving = $this->createPart($client, ['key' => 'sidewalk.left.surface', 'value' => 'paving_stones']);
        $asphalt = $this->createPart($client, ['key' => 'sidewalk.left.surface', 'value' => 'asphalt']);
        $unknownSurface = $this->createPart($client, ['key' => 'sidewalk.left.kerb', 'value' => '2-3']);
        $noSidewalk = $this->createPart($client, ['key' => 'roadway.left.surface', 'value' => 'paving_stones']);
        $em = static::getContainer()->get('doctrine')->getManager();
        foreach ([$onlyPaving['id'], $asphalt['id'], $unknownSurface['id'], $noSidewalk['id']] as $id) {
            foreach ($em->find(NodeGroup::class, $id)->getGroupTags() as $entry) $entry->setApproved(true);
        }
        $em->flush();
        $areas = static::getContainer()->get(StreetPartAspects::class)->routingAreas([$preference]);
        $ids = array_column($areas[$preference] ?? [], 'id');
        // A relation is one observed value: it matches when that value is a
        // selected one, or when the aspect was not observed at all (an
        // unobserved aspect never acts as an alternative); a different
        // observed surface never matches, and without a sidewalk there is
        // nothing to rate.
        self::assertContains($onlyPaving['id'], $ids);
        self::assertContains($unknownSurface['id'], $ids);
        self::assertNotContains($asphalt['id'], $ids);
        self::assertNotContains($noSidewalk['id'], $ids);
        $routing = static::getContainer()->get(Routing::class);
        $avoid = $routing->customModelFor([$preference => 'avoid'], [], [], $areas);
        self::assertSame('0.01', $avoid['priority'][0]['multiply_by']);
        self::assertStringStartsWith('in_', $avoid['priority'][0]['if']);
        $asphaltAreas = static::getContainer()->get(StreetPartAspects::class)->routingAreas(['aspect.sidewalk-asphalt']);
        self::assertContains($asphalt['id'], array_column($asphaltAreas['aspect.sidewalk-asphalt'], 'id'));
        self::assertNotContains($onlyPaving['id'], array_column($asphaltAreas['aspect.sidewalk-asphalt'], 'id'));
    }

    public function testAnAlternativeSidewalkOnAnotherRelationExemptsTheMatchedCorridor(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->installCatalog();
        $client->loginUser($this->createUser('structured-engulfed-admin@example.test', ['admin']));
        // One relation observes the left sidewalk as asphalt, another
        // covers the same section with a non-asphalt right sidewalk: the
        // section offers a comfortable alternative, so the asphalt
        // preference must not penalize it.
        $suffix = bin2hex(random_bytes(4));
        $members = [['providerNodeId' => 'n'.$suffix.'1', 'latitude' => 54.791, 'longitude' => 9.437], ['providerNodeId' => 'n'.$suffix.'2', 'latitude' => 54.792, 'longitude' => 9.438]];
        $asphalt = $this->createPart($client, ['key' => 'sidewalk.left.surface', 'value' => 'asphalt'], $members);
        $alternative = $this->createPart($client, ['key' => 'sidewalk.right.surface', 'value' => 'paving_stones'], $members);
        $em = static::getContainer()->get('doctrine')->getManager();
        foreach ([$asphalt['id'], $alternative['id']] as $id) {
            foreach ($em->find(NodeGroup::class, $id)->getGroupTags() as $entry) $entry->setApproved(true);
        }
        $em->flush();

        // The alternative's corridor covers the matched corridor entirely:
        // nothing remains, so the preference produces no area and no custom
        // model statement at all.
        $aspects = static::getContainer()->get(StreetPartAspects::class);
        $areas = $aspects->routingAreas(['aspect.sidewalk-asphalt']);
        self::assertSame([], $areas);
        self::assertNull(static::getContainer()->get(Routing::class)->customModelFor(['aspect.sidewalk-asphalt' => 'avoid'], [], [], $areas));

        // Without the alternative observation the corridor matches again.
        foreach ($em->find(NodeGroup::class, $alternative['id'])->getGroupTags() as $entry) $entry->setApproved(false);
        $em->flush();
        self::assertSame([$asphalt['id']], array_column($aspects->routingAreas(['aspect.sidewalk-asphalt'])['aspect.sidewalk-asphalt'], 'id'));
    }

    public function testAPartiallyOverlappingAlternativeClipsTheCorridorToTheUncoveredStretch(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->installCatalog();
        $client->loginUser($this->createUser('structured-clip-admin@example.test', ['admin']));
        $suffix = bin2hex(random_bytes(4));
        $long = [['providerNodeId' => 'n'.$suffix.'1', 'latitude' => 54.791, 'longitude' => 9.437], ['providerNodeId' => 'n'.$suffix.'2', 'latitude' => 54.792, 'longitude' => 9.438], ['providerNodeId' => 'n'.$suffix.'3', 'latitude' => 54.793, 'longitude' => 9.439]];
        $asphalt = $this->createPart($client, ['key' => 'sidewalk.left.surface', 'value' => 'asphalt'], $long);
        $alternative = $this->createPart($client, ['key' => 'sidewalk.right.surface', 'value' => 'paving_stones'], [['providerNodeId' => 'n'.$suffix.'2', 'latitude' => 54.792, 'longitude' => 9.438], ['providerNodeId' => 'n'.$suffix.'3', 'latitude' => 54.793, 'longitude' => 9.439]]);
        $em = static::getContainer()->get('doctrine')->getManager();
        foreach ([$asphalt['id'], $alternative['id']] as $id) {
            foreach ($em->find(NodeGroup::class, $id)->getGroupTags() as $entry) $entry->setApproved(true);
        }
        $em->flush();

        // The alternative covers only the second half of the asphalt range:
        // the clipped corridor keeps exactly the stretch without one.
        $areas = static::getContainer()->get(StreetPartAspects::class)->routingAreas(['aspect.sidewalk-asphalt']);
        $ids = array_column($areas['aspect.sidewalk-asphalt'], 'id');
        self::assertContains($asphalt['id'], $ids);
        $maxLatitude = 0.0;
        $geometry = array_values(array_filter($areas['aspect.sidewalk-asphalt'], static fn (array $area): bool => $area['id'] === $asphalt['id']))[0]['area'];
        array_walk_recursive($geometry['coordinates'], static function (float $coordinate) use (&$maxLatitude): void {
            $maxLatitude = max($maxLatitude, $coordinate);
        });
        self::assertGreaterThan(54.791, $maxLatitude);
        self::assertLessThan(54.7925, $maxLatitude);
    }

    public function testSidesAreIndependentObservationsRedefined(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->installCatalog();
        $client->loginUser($this->createUser('structured-sides@example.test', ['editor']));
        $members = [['providerNodeId' => 'n'.bin2hex(random_bytes(4)).'1', 'latitude' => 54.791, 'longitude' => 9.437], ['providerNodeId' => 'n'.bin2hex(random_bytes(4)).'2', 'latitude' => 54.792, 'longitude' => 9.438]];
        $left = $this->createPart($client, ['key' => 'sidewalk.left.kerb', 'value' => '2-3'], $members);
        $right = $this->createPart($client, ['key' => 'sidewalk.right.kerb', 'value' => '3-4'], $members);
        // Sides live on their own relations; both are ordinary observations.
        self::assertSame([['key' => 'sidewalk.left.kerb', 'value' => '2-3']], $left['tags']);
        self::assertSame([['key' => 'sidewalk.right.kerb', 'value' => '3-4']], $right['tags']);
    }

    public function testGrammarAndNearGrammarPayloadsAreRejected(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('structured-validation@example.test', ['editor']));
        $part = $this->createPart($client, ['key' => 'sidewalk.left.width', 'value' => '<80']);
        $badKeys = [
            'unknown.left.width', // structured shape, type outside the catalog
            'sidewalk.left.1.width', // the former indexed grammar shape
            'sidewalk.left.width.extra', // extra segment
            '.left.width', // empty type
            'sidewalk.left.unknown', // aspect outside the type's catalog
        ];
        foreach ($badKeys as $key) {
            $client->jsonRequest('POST', '/api/node-groups', ['id' => $part['id'], 'name' => 'must roll back', 'tags' => [['key' => $key, 'value' => '<80']]]);
            self::assertResponseStatusCodeSame(422);
        }
        // A second tag on one relation is the composed cross-section coming
        // back: rejected under one observation = one relation.
        $client->jsonRequest('POST', '/api/node-groups', ['id' => $part['id'], 'tags' => [['key' => 'sidewalk.left.width', 'value' => '<80'], ['key' => 'sidewalk.right.width', 'value' => '<200']]]);
        self::assertResponseStatusCodeSame(422);
        // Values outside the catalog are rejected atomically.
        $client->jsonRequest('POST', '/api/node-groups', ['id' => $part['id'], 'name' => 'must roll back', 'tags' => [['key' => 'sidewalk.left.width', 'value' => '2.5']]]);
        self::assertResponseStatusCodeSame(422);
        $client->request('GET', '/api/node-groups');
        $reloaded = array_values(array_filter(json_decode($client->getResponse()->getContent(), true), fn ($g) => $g['id'] === $part['id']))[0];
        self::assertNull($reloaded['name']);
        self::assertSame($part['tags'], $reloaded['tags']);
        $tables = static::getContainer()->get('doctrine')->getConnection()->createSchemaManager()->listTableNames();
        self::assertSame([], array_values(array_intersect(['aspect_types', 'aspect_attributes', 'aspect_preferences', 'street_part_aspects'], $tables)));
    }

    public function testFormerGrammarShapesAreOrdinaryTags(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('structured-plain@example.test', ['editor']));
        // A key only declares a cross-section position when a side token sits
        // in the second dot segment; other shapes are plain tags, each on
        // its own relation like every observation.
        $plainKeys = [
            'way.sidewalk.left.width', // removed namespace prefix, no side in segment two
            'sidewalk.1.width', // side-less grammar
            'sidewalk.west.width', // compass sides are no side tokens here
            'sidewalk.LEFT.width', // side tokens are lowercase
            'sidewalk:left:width', // colon-separated OSM-style key
        ];
        foreach ($plainKeys as $key) {
            $part = $this->createPart($client, ['key' => $key, 'value' => 'plain']);
            self::assertSame([['key' => $key, 'value' => 'plain']], $part['tags']);
        }
    }

    public function testRetiredValuesAndCatalogFailurePreserveData(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $client->loginUser($this->createUser('structured-retired@example.test', ['editor']));
        $path = tempnam(sys_get_temp_dir(), 'aspect-catalog');
        $definitions = json_decode(file_get_contents(dirname(__DIR__, 2).'/config/aspect-catalog.json'), true);
        file_put_contents($path, json_encode($definitions));
        static::getContainer()->set(AspectCatalog::class, new AspectCatalog($path, new \Psr\Log\NullLogger()));
        try {
            $part = $this->createPart($client, ['key' => 'sidewalk.left.width', 'value' => '<80']);
            // Retire the stored value from the catalog.
            foreach ($definitions['types'] as &$type) {
                if ($type['name'] !== 'sidewalk') {
                    continue;
                }
                foreach ($type['attributes'] as &$attribute) {
                    if ($attribute['key'] === 'width') {
                        $attribute['values'] = ['<100', '<150', '<200'];
                    }
                }
                unset($attribute);
            }
            unset($type);
            file_put_contents($path, json_encode($definitions));
            // An unchanged echo of the relation's own observation stays valid.
            $client->jsonRequest('POST', '/api/node-groups', ['id' => $part['id'], 'tags' => $part['tags']]);
            self::assertResponseIsSuccessful();
            $em = static::getContainer()->get('doctrine')->getManager();
            $group = $em->find(NodeGroup::class, $part['id']);
            foreach ($group->getGroupTags() as $entry) $entry->setApproved(true);
            $em->flush();
            // The stored retired value keeps matching existing preferences.
            self::assertContains($part['id'], array_column(static::getContainer()->get(StreetPartAspects::class)->routingAreas(['aspect.sidewalk-wide'])['aspect.sidewalk-wide'], 'id'));
            // A retired value cannot be observed on a new observation relation.
            $client->loginUser($this->createUser('structured-retired-other@example.test', ['editor']));
            $client->jsonRequest('POST', '/api/node-groups', ['members' => [['providerNodeId' => 'n-'.bin2hex(random_bytes(4)), 'latitude' => 54.791, 'longitude' => 9.437], ['providerNodeId' => 'n-'.bin2hex(random_bytes(4)), 'latitude' => 54.792, 'longitude' => 9.438]], 'tags' => [['key' => 'sidewalk.left.width', 'value' => '<80']]]);
            self::assertResponseStatusCodeSame(422);
            file_put_contents($path, '{');
            $client->request('GET', '/api/editing-catalog');
            self::assertResponseStatusCodeSame(503);
            $client->jsonRequest('POST', '/api/node-groups', ['members' => [['providerNodeId' => 'n-'.bin2hex(random_bytes(4)), 'latitude' => 54.791, 'longitude' => 9.437], ['providerNodeId' => 'n-'.bin2hex(random_bytes(4)), 'latitude' => 54.792, 'longitude' => 9.438]], 'tags' => [['key' => 'sidewalk.left.surface', 'value' => 'asphalt']]]);
            self::assertResponseStatusCodeSame(503);
        } finally {
            unlink($path);
        }
    }

    public function testPublicCatalogAndUnavailableResponse(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/editing-catalog');
        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('footway', json_decode($client->getResponse()->getContent(), true)['wayVocabularies']);
        $client->disableReboot();
        // Reboot once before replacing the previously initialized reader.
        static::ensureKernelShutdown();
        $client = static::createClient();
        static::getContainer()->set(EditingVocabulary::class, new EditingVocabulary('/missing/vocabulary.json', new \Psr\Log\NullLogger()));
        $client->request('GET', '/api/editing-catalog');
        self::assertResponseStatusCodeSame(503);
        self::assertSame(['error' => 'editing_vocabulary_unavailable'], json_decode($client->getResponse()->getContent(), true));
    }

    public function testWholeWayObservationRelationsFollowTheWayVocabulary(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $client->loginUser($this->createUser('way-vocabulary-editor@example.test', ['editor']));
        $temp = sys_get_temp_dir() . '/way-fixture-' . bin2hex(random_bytes(4));
        mkdir($temp . '/osm-data', recursive: true);
        file_put_contents($temp . '/osm-data/flensburg.geojson', json_encode(['features' => [['id' => 'w999999999', 'properties' => ['highway' => 'test_footway']], ['id' => 'w999999998', 'properties' => ['highway' => 'test_residential']]]]));
        $vocabularyFile = $temp . '/vocabulary.json';
        file_put_contents($vocabularyFile, json_encode(['way' => ['test_footway' => [['key' => 'surface', 'values' => ['asphalt', 'uneven']]]]]));
        $vocabulary = new EditingVocabulary($vocabularyFile, new \Psr\Log\NullLogger());
        static::getContainer()->set(WayObservationVocabulary::class, new WayObservationVocabulary($vocabulary, $temp));
        try {
            // A whole-way observation is a single-member relation anchored on
            // the way identity node; the way vocabulary restricts its key.
            $client->jsonRequest('POST', '/api/node-groups', ['members' => [['providerNodeId' => 'w999999999', 'latitude' => 54.79, 'longitude' => 9.43]], 'tags' => [['key' => 'surface', 'value' => 'asphalt']]]);
            self::assertResponseStatusCodeSame(201);
            $way = json_decode($client->getResponse()->getContent(), true);
            $this->groups[] = $way['id'];
            $this->nodes[] = $way['members'][0]['id'];
            self::assertCount(1, $way['members']);
            self::assertNull($way['area']);
            $client->jsonRequest('POST', '/api/node-groups', ['members' => [['providerNodeId' => 'w999999999', 'latitude' => 54.79, 'longitude' => 9.43]], 'tags' => [['key' => 'unknown', 'value' => 'yes']]]);
            self::assertResponseStatusCodeSame(422);
            $client->jsonRequest('POST', '/api/node-groups', ['members' => [['providerNodeId' => 'w999999999', 'latitude' => 54.79, 'longitude' => 9.43]], 'tags' => [['key' => 'surface', 'value' => 'gravel']]]);
            self::assertResponseStatusCodeSame(422);
            // An untyped (empty-vocabulary) way is unobservable.
            $client->jsonRequest('POST', '/api/node-groups', ['members' => [['providerNodeId' => 'w999999998', 'latitude' => 54.79, 'longitude' => 9.43]], 'tags' => [['key' => 'surface', 'value' => 'asphalt']]]);
            self::assertResponseStatusCodeSame(422);
        } finally {
            unlink($vocabularyFile);
            unlink($temp . '/osm-data/flensburg.geojson');
            rmdir($temp . '/osm-data');
            rmdir($temp);
        }
    }
}
