<?php

declare(strict_types=1);

namespace App\Tests\Formulaire\Sync;

use App\Formulaire\Sync\FormSnapshot;
use PHPUnit\Framework\TestCase;

/** Aplatissement d'un instantané de formulaire en éléments comparables un à un. */
final class FormSnapshotTest extends TestCase
{
    public function testFlattenListsFieldsSettingsRankSocleAndRules(): void
    {
        $flat = FormSnapshot::flatten([
            'capabilities' => ['a' => true, 'b' => true, 'code' => true],
            'settings' => [
                'a' => ['label' => 'A', 'help' => null, 'required' => true, 'tab' => 'props', 'position' => 20, 'addedAt' => '2026-01-01'],
                'b' => ['label' => 'B', 'help' => 'h', 'required' => false, 'tab' => 'props', 'position' => 10],
            ],
            'locked' => ['a'],
            'rules' => [['id' => 'r1', 'type' => 'x']],
        ]);

        self::assertTrue($flat['field:a']);
        self::assertTrue($flat['field:code']);
        self::assertSame('A', $flat['field:a:label']);
        self::assertNull($flat['field:a:help']);
        self::assertTrue($flat['field:a:required']);
        self::assertSame('props', $flat['field:a:tab']);
        self::assertSame(1, $flat['field:a:rank']);
        self::assertSame(0, $flat['field:b:rank']);
        self::assertArrayNotHasKey('field:a:addedAt', $flat);
        self::assertArrayNotHasKey('field:a:position', $flat);
        self::assertTrue($flat['locked:a']);
        self::assertArrayNotHasKey('locked:b', $flat);
        self::assertSame(['id' => 'r1', 'type' => 'x'], $flat['rule:r1']);
    }
}
