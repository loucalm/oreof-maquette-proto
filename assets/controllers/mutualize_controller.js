import { Controller } from '@hotwired/stimulus';

/**
 * Modale « Mutualiser » : recherche et filtre (composantes / formations / parcours) sur la liste
 * des accès, résumé de ce qui est coché, et « Confirmer » actif seulement si au moins un accès est coché.
 */
export default class extends Controller {
    static targets = ['search', 'filter', 'row', 'group', 'summary', 'chips', 'confirm', 'empty'];
    static values = { kind: { type: String, default: 'all' } };

    connect() {
        this.apply();
        this.refresh();
    }

    pickKind(event) {
        this.kindValue = event.currentTarget.dataset.kind;
        this.filterTargets.forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.kind === this.kindValue)));
        this.apply();
    }

    apply() {
        const q = this._norm(this.hasSearchTarget ? this.searchTarget.value : '');
        let visible = 0;
        this.rowTargets.forEach((row) => {
            const show = (this.kindValue === 'all' || row.dataset.kind === this.kindValue)
                && (q === '' || this._norm(row.dataset.text).includes(q));
            row.hidden = !show;
            if (show) visible++;
        });
        this.groupTargets.forEach((g) => {
            g.hidden = !g.querySelector('[data-mutualize-target="row"]:not([hidden])');
        });
        if (this.hasEmptyTarget) this.emptyTarget.hidden = visible > 0;
    }

    refresh() {
        const checked = this.rowTargets.map((r) => r.querySelector('input')).filter((i) => i.checked);
        const count = { composante: 0, formation: 0, parcours: 0 };
        this.chipsTarget.replaceChildren();
        checked.forEach((input) => {
            const row = input.closest('[data-mutualize-target="row"]');
            count[row.dataset.kind]++;
            const chip = document.createElement('button');
            chip.type = 'button';
            chip.className = 'mut-chip';
            chip.textContent = `${row.dataset.label} ×`;
            chip.title = this.summaryTarget.dataset.removeTitle;
            chip.addEventListener('click', () => { input.checked = false; this.refresh(); });
            this.chipsTarget.append(chip);
        });
        const s = this.summaryTarget.dataset;
        this.summaryTarget.textContent = checked.length === 0
            ? s.none
            : s.template
                .replace('%c', count.composante)
                .replace('%f', count.formation)
                .replace('%p', count.parcours);
        this.confirmTarget.disabled = checked.length === 0;
    }

    _norm(s) {
        return (s || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
    }
}
