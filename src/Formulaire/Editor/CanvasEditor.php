<?php

declare(strict_types=1);

namespace App\Formulaire\Editor;

use App\Diplome\Spec\CanvasEntry;
use App\Diplome\Spec\CanvasSpec;
use App\Diplome\Spec\VersionConfig;
use App\Entity\TypeDiplomeVersion;
use App\Formulaire\Builtin\BuiltinScreenRegistry;
use App\Formulaire\CanvasResolver;
use App\Repository\BaseCanvasRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Organisation d'une fiche depuis la colonne de l'éditeur de formulaires : monter, descendre,
 * masquer ou afficher une entrée, retirer un formulaire. Elle s'applique au canevas d'une version
 * de type de diplôme, ou à celui du modèle de base (`$version` null, cf. BaseCanvas) que recopie
 * un nouveau type. Chaque action est enregistrée aussitôt.
 *
 * Un écran intégré ne se retire pas (il ne se masque que s'il est masquable) ; la fiche matière
 * n'a qu'une entrée et ne s'organise pas.
 */
final class CanvasEditor
{
    public const UP = 'up';
    public const DOWN = 'down';

    public function __construct(
        private readonly CanvasResolver $canvas,
        private readonly BaseCanvasRepository $base,
        private readonly BuiltinScreenRegistry $builtins,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function canvasOf(?TypeDiplomeVersion $version): CanvasSpec
    {
        return $this->canvas->forConfig($version?->config());
    }

    /** @return bool faux si l'entrée n'existe pas ou est déjà en bout de fiche */
    public function move(?TypeDiplomeVersion $version, string $fiche, string $key, string $direction): bool
    {
        $entries = $this->entries($version, $fiche);
        $i = $this->indexOf($entries, $key);
        $j = self::UP === $direction ? $i - 1 : $i + 1;
        if (null === $i || $j < 0 || $j >= \count($entries)) {
            return false;
        }
        [$entries[$i], $entries[$j]] = [$entries[$j], $entries[$i]];
        $this->save($version, $fiche, $entries);

        return true;
    }

    /**
     * Ordre complet des entrées (glisser-déposer) : les clés inconnues sont ignorées, les entrées
     * absentes de la liste suivent, dans leur ordre actuel.
     *
     * @param list<string> $keys
     */
    public function reorder(?TypeDiplomeVersion $version, string $fiche, array $keys): bool
    {
        $entries = $this->entries($version, $fiche);
        $rank = array_flip(array_values(array_unique($keys)));
        $listed = array_filter($entries, static fn (CanvasEntry $e) => isset($rank[$e->key]));
        if ([] === $listed) {
            return false;
        }
        usort($listed, static fn (CanvasEntry $a, CanvasEntry $b) => $rank[$a->key] <=> $rank[$b->key]);
        $this->save($version, $fiche, [...$listed, ...array_filter($entries, static fn (CanvasEntry $e) => !isset($rank[$e->key]))]);

        return true;
    }

    /** Masque ou affiche une entrée ; un écran intégré non masquable reste affiché. */
    public function setHidden(?TypeDiplomeVersion $version, string $fiche, string $key, bool $hidden): bool
    {
        $entries = $this->entries($version, $fiche);
        $i = $this->indexOf($entries, $key);
        if (null === $i || ($hidden && !$this->hideable($fiche, $entries[$i]))) {
            return false;
        }
        $e = $entries[$i];
        $entries[$i] = new CanvasEntry($e->key, $e->form, $e->builtin, $e->label, $hidden);
        $this->save($version, $fiche, $entries);

        return true;
    }

    /** Retire un formulaire de la fiche (ses saisies restent rangées sous sa clé) ; jamais un écran intégré. */
    public function remove(?TypeDiplomeVersion $version, string $fiche, string $key): bool
    {
        $entries = $this->entries($version, $fiche);
        $i = $this->indexOf($entries, $key);
        if (null === $i || $entries[$i]->isBuiltin()) {
            return false;
        }
        $form = $this->canvas->form($entries[$i]);
        array_splice($entries, $i, 1);
        if (null === $version && null !== $form && $form->getDefaultEntryKey() === $key) {
            // modèle de base : le formulaire ne réclame plus d'entrée par défaut, sinon il reviendrait
            $form->setDefaultEntryKey(null)->setDefaultEntryPosition(null);
        }
        $this->save($version, $fiche, $entries);

        return true;
    }

    /** Ajoute une entrée en fin de fiche. */
    public function append(?TypeDiplomeVersion $version, string $fiche, CanvasEntry $entry): void
    {
        $entries = $this->entries($version, $fiche);
        $entries[] = $entry;
        $this->save($version, $fiche, $entries);
    }

    public function hideable(string $fiche, CanvasEntry $entry): bool
    {
        return !$entry->isBuiltin() || true === $this->builtins->get($fiche, (string) $entry->builtin)?->hideable();
    }

    /** @return list<CanvasEntry> */
    private function entries(?TypeDiplomeVersion $version, string $fiche): array
    {
        if (!\in_array($fiche, CanvasSpec::FORMATION_FICHES, true)) {
            throw new \InvalidArgumentException(sprintf('Fiche « %s » sans organisation.', $fiche));
        }

        return array_values($this->canvasOf($version)->entries($fiche));
    }

    /** @param list<CanvasEntry> $entries */
    private function indexOf(array $entries, string $key): ?int
    {
        foreach ($entries as $i => $e) {
            if ($e->key === $key) {
                return $i;
            }
        }

        return null;
    }

    /** @param list<CanvasEntry> $entries */
    private function save(?TypeDiplomeVersion $version, string $fiche, array $entries): void
    {
        $canvas = $this->canvasOf($version)->withEntries($fiche, $entries);
        if (null === $version) {
            $this->base->store($canvas);
        } else {
            $version->setConfig(VersionConfig::fromArray(['canvas' => $canvas->toArray()] + $version->config()->toArray()));
        }
        $this->em->flush();
    }
}
