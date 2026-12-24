<?php

namespace App\Tests\Service;

use App\Service\TagKeyLabeler;
use App\Service\TagTranslationCatalog;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TagKeyLabelerTest extends KernelTestCase
{
    public function testUnknownKeyFallsBackToThePrettifiedKey(): void
    {
        $labeler = static::getContainer()->get(TagKeyLabeler::class);
        self::assertSame('some unknown key', $labeler->label('some_unknown_key'));
    }

    public function testCatalogueLabelsAreUsedPerLocale(): void
    {
        $labeler = static::getContainer()->get(TagKeyLabeler::class);
        self::assertSame('Rollstuhlzugänglichkeit', $labeler->label('wheelchair', 'de'));
        self::assertSame('Öffnungszeiten', $labeler->label('opening_hours', 'de'));
        self::assertSame('opening hours', $labeler->label('opening_hours', 'en'));
    }

    public function testValuesAreContextualAndUnknownValuesArePreserved(): void
    {
        $labeler = static::getContainer()->get(TagKeyLabeler::class);
        self::assertSame('Ja', $labeler->valueLabel('wheelchair', 'yes', 'de'));
        self::assertSame('Yes', $labeler->valueLabel('wheelchair', 'yes', 'en'));
        self::assertSame('yes', $labeler->valueLabel('name', 'yes', 'de'));
        self::assertSame('my_place & <name>', $labeler->valueLabel('name', 'my_place & <name>', 'de'));
    }

    public function testStructuredKeysAndValueContextsFollowTheGrammar(): void
    {
        self::assertSame(['type' => 'kerb', 'side' => 'left', 'aspect' => 'height'], TagTranslationCatalog::structuredKeyParts('kerb.left.height'));
        self::assertNull(TagTranslationCatalog::structuredKeyParts('kerb.left'));
        self::assertNull(TagTranslationCatalog::structuredKeyParts('kerb.middle.height'));
        self::assertNull(TagTranslationCatalog::structuredKeyParts('kerb..height'));
        // Route preference keys are atomic identifiers, not composites.
        self::assertNull(TagTranslationCatalog::structuredKeyParts('aspect.kerb-high'));
        self::assertSame('height', TagTranslationCatalog::valueContextKey('kerb.right.height'));
        self::assertSame('wheelchair', TagTranslationCatalog::valueContextKey('wheelchair'));
        self::assertSame(TagTranslationCatalog::valueId('height', '0'), TagTranslationCatalog::valueId('kerb.left.height', '0'));
        self::assertNotSame(TagTranslationCatalog::valueId('height', '0'), TagTranslationCatalog::valueId('width', '0'));
    }

    public function testStructuredKeysComposeReusablePartLabelsAndShareAspectValues(): void
    {
        $directory = sys_get_temp_dir().'/tag-labeler-'.bin2hex(random_bytes(8));
        mkdir($directory);
        file_put_contents($directory.'/tags.de.xlf', '<?xml version="1.0" encoding="utf-8"?>
<xliff xmlns="urn:oasis:names:tc:xliff:document:2.0" version="2.0" srcLang="en" trgLang="de">
  <file id="tags">
    <unit id="k_kerb" name="key:kerb">
      <segment state="translated"><source>kerb</source><target>Bordsteinkante</target></segment>
    </unit>
    <unit id="k_left" name="key:left">
      <segment state="translated"><source>left</source><target>links</target></segment>
    </unit>
    <unit id="k_right" name="key:right">
      <segment state="translated"><source>right</source><target>rechts</target></segment>
    </unit>
    <unit id="k_height" name="key:height">
      <segment state="translated"><source>height</source><target>Höhe</target></segment>
    </unit>
    <unit id="t_height_0" name="value:[&quot;height&quot;,&quot;0&quot;]">
      <segment state="translated"><source>0</source><target>keine Kante</target></segment>
    </unit>
  </file>
</xliff>');
        try {
            $catalog = new TagTranslationCatalog($directory);
            $labeler = new TagKeyLabeler($catalog, static::getContainer()->get('translation.locale_switcher'));
            // One part entry set serves every side/aspect combination.
            self::assertSame('Bordsteinkante links Höhe', $labeler->label('kerb.left.height', 'de'));
            self::assertSame('Bordsteinkante rechts Höhe', $labeler->label('kerb.right.height', 'de'));
            // Missing part labels fall back per part, not to the raw key.
            self::assertSame('sidewalk center width', $labeler->label('sidewalk.center.width', 'de'));
            // Values are contextual on the aspect part alone, shared across sides.
            self::assertSame('keine Kante', $labeler->valueLabel('kerb.left.height', '0', 'de'));
            self::assertSame('keine Kante', $labeler->valueLabel('kerb.right.height', '0', 'de'));
            self::assertSame('15', $labeler->valueLabel('kerb.left.height', '15', 'de'));
            // Untranslated parts keep their raw text; atomic keys stay whole.
            self::assertSame('Bordsteinkante', $labeler->label('kerb', 'de'));
        } finally {
            foreach (glob($directory.'/*') as $path) {
                unlink($path);
            }
            rmdir($directory);
        }
    }
}
