<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Formulaire\FormResolver;
use App\Formulaire\ResolvedField;
use App\Repository\NodeTypeRepository;
use App\Tests\Support\ResetsDatabase;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Un champ ajouté à un formulaire du modèle de base garde sa date d'ajout (`since`), sans tag « ajouté ». */
final class FieldSinceTest extends WebTestCase
{
    use ResetsDatabase;

    public function testFieldAddedToBaseFormRecordsSince(): void
    {
        $client = static::createClient();
        $this->resetDatabase();
        $base = static::getContainer()->get(NodeTypeRepository::class)->findOneByKey('param_organisation_formation');

        $client->request('POST', sprintf('/administration/node-types/%d/champs', $base->getId()), ['label' => 'Nouveau', 'confirmImpact' => '1']);
        self::assertResponseRedirects();

        $this->em->clear();
        $base = static::getContainer()->get(NodeTypeRepository::class)->findOneByKey('param_organisation_formation');
        self::assertSame(date('Y-m-d'), $base->getFieldSettings()['nouveau']['since'] ?? null);
        $field = array_values(array_filter(static::getContainer()->get(FormResolver::class)->fields($base), static fn (ResolvedField $f) => 'nouveau' === $f->getKey()))[0];
        self::assertNotContains(ResolvedField::ADDED, $field->origins);
    }
}
