import { Controller } from '@hotwired/stimulus';

/**
 * Constructeur de formulaire : un clic sur un champ le surligne dans la liste et affiche
 * ses propriétés dans le panneau de droite (au lieu de le déplier sur place).
 * La sélection est mémorisée (sessionStorage) pour survivre au rafraîchissement par
 * morphing qui suit chaque enregistrement.
 */
export default class extends Controller {
    static targets = ['row', 'pane', 'placeholder', 'close'];

    static values = { storageKey: String };

    connect() {
        this._restore();
        this._onMorph = () => this._restore();
        document.addEventListener('turbo:morph', this._onMorph);
    }

    disconnect() {
        document.removeEventListener('turbo:morph', this._onMorph);
    }

    select(event) {
        // les boutons de la ligne (cadenas, œil, poubelle) et la poignée de glisser gardent leur rôle
        if (event.target.closest('form, button, a, .drag-handle')) return;
        this._show(event.currentTarget.dataset.key, true);
    }

    key(event) {
        if (event.target !== event.currentTarget) return;
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            this._show(event.currentTarget.dataset.key, true);
        } else if (event.key === 'Escape') {
            this.clear();
        }
    }

    clear() {
        this._show(null, false);
        this._store(null);
    }

    /** Changement d'onglet : un champ qui n'y est plus visible est désélectionné. */
    tabChanged() {
        const row = this._row(this.current);
        if (row && !this._visible(row)) this.clear();
        else if (!row && this.current) this._restore();
    }

    _restore() {
        const key = this._load();
        const row = this._row(key);
        this._show(row && this._visible(row) ? key : null, false);
    }

    _show(key, focusPane) {
        this.current = key;
        let found = false;
        this.rowTargets.forEach((r) => {
            const on = r.dataset.key === key;
            r.classList.toggle('field-row-selected', on);
            r.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        this.paneTargets.forEach((p) => {
            p.hidden = p.dataset.key !== key;
            found ||= !p.hidden;
        });
        this.placeholderTarget.hidden = found;
        if (this.hasCloseTarget) this.closeTarget.hidden = !found;
        if (found) this._store(key);
        if (found && focusPane) {
            this.paneTargets.find((p) => !p.hidden)?.querySelector('input[name=label]')?.focus({ preventScroll: true });
        }
    }

    _row(key) {
        return key ? this.rowTargets.find((r) => r.dataset.key === key) : null;
    }

    _visible(row) {
        return !row.closest('[hidden]');
    }

    _store(key) {
        try {
            if (key) sessionStorage.setItem(this.storageKeyValue, key);
            else sessionStorage.removeItem(this.storageKeyValue);
        } catch { /* stockage indisponible */ }
    }

    _load() {
        try { return sessionStorage.getItem(this.storageKeyValue); } catch { return null; }
    }
}
