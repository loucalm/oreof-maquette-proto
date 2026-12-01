<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Diplome\Spec\CanvasEntry;
use App\Diplome\Spec\CanvasSpec;
use App\Diplome\Spec\VersionConfig;
use App\Entity\NodeType;
use App\Entity\TypeDiplome;
use App\Formulaire\CanvasResolver;
use App\Formulaire\FormResolver;
use App\Formulaire\VariantFactory;
use App\Tests\Support\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** `app:formulaires:recopier` : donne leurs copies aux versions existantes et aplatit les anciennes variantes. */
final class RecopierFormulairesCommandTest extends DatabaseTestCase
{
    public function testCommandMaterializesExistingVersions(): void
    {
        $version = $this->em->getRepository(TypeDiplome::class)->findOneBy(['key' => 'M'])->latestVersion();
        $resolver = static::getContainer()->get(CanvasResolver::class);
        $canvas = $resolver->forConfig($version->config());
        $canvas = $canvas->withEntries(CanvasSpec::FORMATION, array_map(
            static fn (CanvasEntry $e) => 'presentation' === $e->key ? new CanvasEntry($e->key, 'param_presentation_formation', null, $e->label, $e->hidden) : $e,
            $canvas->entries(CanvasSpec::FORMATION),
        ));
        $version->setConfig(VersionConfig::fromArray(['canvas' => $canvas->toArray(), 'elementForms' => []] + array_diff_key($version->config()->toArray(), ['elementForms' => 1])));
        $this->em->flush();

        self::assertSame(0, $this->recopier());

        $this->em->clear();
        $config = $this->em->getRepository(TypeDiplome::class)->findOneBy(['key' => 'M'])->latestVersion()->config();
        $form = $this->form((string) $resolver->forConfig($config)->entry(CanvasSpec::FORMATION, 'presentation')->form);
        self::assertTrue($form->isCopy());
        self::assertSame('param_presentation_formation', $form->getOrigin()->getKey());
        self::assertNotEmpty($config->elementForms);
    }

    public function testCommandFlattensVariantKeepingFields(): void
    {
        $base = $this->form('param_presentation_formation');
        $variant = static::getContainer()->get(VariantFactory::class)->create($base, 'Variante');
        $variant->setCapabilities(['rythme' => false]);
        $variant->setFieldSetting('contenu', ['label' => 'Programme']);
        $this->em->flush();
        $before = $this->snapshot($variant);

        self::assertSame(0, $this->recopier());

        $this->em->clear();
        $flat = $this->form($variant->getKey());
        self::assertNull($flat->getParent());
        self::assertSame('param_presentation_formation', $flat->getOrigin()?->getKey());
        self::assertSame($before, $this->snapshot($flat));
    }

    private function recopier(): int
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:formulaires:recopier'));

        return $tester->execute([]);
    }

    /** @return array<string, array{string, bool, string, int}> */
    private function snapshot(NodeType $form): array
    {
        $out = [];
        foreach (static::getContainer()->get(FormResolver::class)->fields($form) as $f) {
            $out[$f->getKey()] = [$f->label, $f->required, $f->tab, $f->position];
        }

        return $out;
    }

    private function form(string $key): NodeType
    {
        return $this->em->getRepository(NodeType::class)->findOneBy(['key' => $key]);
    }
}
