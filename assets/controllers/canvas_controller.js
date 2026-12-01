import { Controller } from '@hotwired/stimulus';

/**
 * Canevas d'une fiche (formation, parcours) : ajout d'une entrée depuis le
 * prototype (`__name__` remplacé par un index neuf), retrait, et déplacement
 * d'une entrée vers le haut / le bas. Les entrées se déplacent comme nœuds du
 * DOM : leur rang est porté par le champ `position`, renuméroté à chaque
 * changement (`renumber()`), l'ordre des champs soumis n'a donc pas d'importance.
 * Un formulaire de départ ne sert qu'une fois par fiche : déjà choisi dans une ligne, il est
 * indisponible dans les autres (`refreshUsed()`, le serveur refuse aussi le doublon).
 */
export default class extends Controller {
    static targets = ['list'];
    static values = { prototype: String, index: Number };

    connect() {
        this.renumber();
        this.refreshUsed();
    }

    refreshUsed() {
        const selects = [...this.listTarget.querySelectorAll('[data-form-pick-target=root]')];
        selects.forEach((select) => {
            const others = new Set(selects.filter((s) => s !== select).map((s) => s.value).filter(Boolean));
            [...select.options].forEach((option) => {
                option.disabled = option.value !== '' && others.has(option.value);
            });
        });
    }

    add() {
        const html = this.prototypeValue.replaceAll('__name__', String(this.indexValue));
        this.indexValue += 1;
        this.listTarget.insertAdjacentHTML('beforeend', html);
        this.renumber();
        this.refreshUsed();
    }

    remove(event) {
        event.currentTarget.closest('[data-canvas-row]')?.remove();
        this.renumber();
        this.refreshUsed();
    }

    up(event) {
        const row = event.currentTarget.closest('[data-canvas-row]');
        const previous = row?.previousElementSibling;
        if (!row || !previous?.matches('[data-canvas-row]')) return;
        this.listTarget.insertBefore(row, previous);
        this.renumber();
    }

    down(event) {
        const row = event.currentTarget.closest('[data-canvas-row]');
        const next = row?.nextElementSibling;
        if (!row || !next?.matches('[data-canvas-row]')) return;
        this.listTarget.insertBefore(next, row);
        this.renumber();
    }

    renumber() {
        this.listTarget.querySelectorAll('[data-canvas-row]').forEach((row, index) => {
            const position = row.querySelector('[data-canvas-position]');
            if (position) position.value = String(index);
        });
    }
}
