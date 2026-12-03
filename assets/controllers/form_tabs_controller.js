import { Controller } from '@hotwired/stimulus';

/**
 * Onglets du constructeur de formulaire, en bandeau au-dessus des champs.
 *  - clic sur un onglet : affiche ses champs ; l'onglet actif est mémorisé (sessionStorage)
 *    pour survivre au rechargement du cadre après chaque action ;
 *  - crayon : le nom devient éditable (Entrée = enregistrer, Échap = annuler) ;
 *  - + : crée un onglet vide côté navigateur (ajout mineur, sans confirmation) ; il est enregistré avec le
 *    premier champ ou séparateur qu'on y ajoute (les modales d'ajout visent l'onglet actif).
 *    En attendant, il est gardé en sessionStorage : il survit au rechargement de la page
 *    (chaque modification enregistrée la recharge) et disparaît dès que le serveur le connaît.
 */
export default class extends Controller {
    static targets = ['strip', 'tab', 'panel', 'empty', 'tabInput', 'tabName', 'renameForm', 'localTab'];

    static values = { storageKey: String, emptyLabel: String, initial: String };

    connect() {
        // onglets vides créés plus tôt : remis avant de choisir l'onglet affiché (la colonne peut en demander un)
        this._restoreLocalTabs();
        // onglet demandé par la colonne de gauche de l'éditeur (`?onglet=`) : il prime sur le dernier ouvert
        if (this.initialValue && this.tabTargets.some((t) => t.dataset.tab === this.initialValue)) this._store(this.initialValue);
        this._restore();
        // la page se rafraîchit par morphing (meta turbo-refresh-method) : le contrôleur reste
        // connecté mais le HTML du serveur remet tous les panneaux masqués → on réapplique l'onglet actif
        this._onMorph = () => this._restore();
        document.addEventListener('turbo:morph', this._onMorph);
    }

    disconnect() {
        document.removeEventListener('turbo:morph', this._onMorph);
    }

    _restore() {
        this._restoreLocalTabs();
        const tabs = this.tabTargets.map((t) => t.dataset.tab);
        const remembered = this._load();
        this._activate(tabs.includes(remembered) ? remembered : (tabs[0] ?? null));
    }

    select({ params }) {
        this._activate(params.tab);
    }

    add() {
        const existing = new Set(this.tabTargets.map((t) => t.dataset.tab));
        let name = this.emptyLabelValue;
        for (let i = 2; existing.has(name); i++) name = `${this.emptyLabelValue} ${i}`;

        const tab = this._insertLocalTab(name);
        this._saveLocalTabs();
        this._activate(name);
        this._openRename(tab);
    }

    /** Onglet vide, pas encore enregistré : rien à perdre, pas de confirmation. */
    removeLocal(event) {
        const tab = event.currentTarget.closest('[data-tab]');
        const wasActive = tab.dataset.tab === this.active;
        tab.remove();
        this._saveLocalTabs();
        if (wasActive) this._activate(this.tabTargets[0]?.dataset.tab ?? null);
    }

    _insertLocalTab(name) {
        const tab = this.localTabTarget.content.firstElementChild.cloneNode(true);
        this._setLocalName(tab, name);
        this.stripTarget.insertBefore(tab, this.stripTarget.querySelector('.ftab-add'));

        return tab;
    }

    /** Onglets encore vides créés dans cette session : remis après chaque rechargement, oubliés une fois enregistrés. */
    _restoreLocalTabs() {
        if (!this.hasLocalTabTarget) return;
        const server = new Set(this.tabTargets.filter((t) => !t.dataset.local).map((t) => t.dataset.tab));
        const shown = new Set(this.tabTargets.filter((t) => t.dataset.local).map((t) => t.dataset.tab));
        this._loadLocalTabs().filter((name) => !server.has(name) && !shown.has(name)).forEach((name) => this._insertLocalTab(name));
        this.tabTargets.filter((t) => t.dataset.local && server.has(t.dataset.tab)).forEach((t) => t.remove());
        this._saveLocalTabs();
    }

    _saveLocalTabs() {
        const names = this.tabTargets.filter((t) => t.dataset.local).map((t) => t.dataset.tab);
        try { sessionStorage.setItem(`${this.storageKeyValue}:local`, JSON.stringify(names)); } catch { /* stockage indisponible */ }
        // la colonne de gauche de l'éditeur montre aussi ces onglets (cf. nav_local_tabs_controller)
        window.dispatchEvent(new CustomEvent('form-tabs:local', { detail: { key: `${this.storageKeyValue}:local` } }));
    }

    _loadLocalTabs() {
        try {
            const names = JSON.parse(sessionStorage.getItem(`${this.storageKeyValue}:local`) ?? '[]');

            return Array.isArray(names) ? names.filter((n) => typeof n === 'string' && n !== '') : [];
        } catch {
            return [];
        }
    }


    startRename(event) {
        this._openRename(event.currentTarget.closest('[data-tab]'));
    }

    renameKey(event) {
        const form = event.target.form;
        const tab = form.closest('[data-tab]');
        if (event.key === 'Escape') {
            event.preventDefault();
            this._closeRename(tab);
        } else if (event.key === 'Enter') {
            event.preventDefault();
            const name = event.target.value.trim();
            if (!name || name.includes('/') || name === tab.dataset.tab) return this._closeRename(tab);
            if (this.tabTargets.some((t) => t !== tab && t.dataset.tab === name)) {
                event.target.setCustomValidity('Un onglet porte déjà ce nom.');
                event.target.reportValidity();
                return;
            }
            if (tab.dataset.local) {
                const wasActive = tab.dataset.tab === this.active;
                this._setLocalName(tab, name);
                this._closeRename(tab);
                this._saveLocalTabs();
                if (wasActive) this._activate(name);
            } else {
                this._store(name);
                form.requestSubmit();
            }
        } else {
            event.target.setCustomValidity('');
        }
    }

    cancelRename(event) {
        // laisser la soumission (Entrée) se faire avant de refermer
        setTimeout(() => {
            const tab = event.target.closest('[data-tab]');
            if (tab?.isConnected) this._closeRename(tab);
        }, 150);
    }

    _openRename(tab) {
        const form = tab.querySelector('.ftab-rename');
        if (!form) return;
        const input = form.querySelector('input');
        input.value = tab.dataset.tab;
        tab.querySelector('.ftab-name').hidden = true;
        form.hidden = false;
        input.focus();
        input.select();
    }

    _closeRename(tab) {
        const form = tab.querySelector('.ftab-rename');
        if (!form) return;
        form.hidden = true;
        tab.querySelector('.ftab-name').hidden = false;
    }

    _setLocalName(tab, name) {
        tab.dataset.tab = name;
        const btn = tab.querySelector('.ftab-name');
        btn.textContent = name;
        btn.dataset.formTabsTabParam = name;
    }

    _activate(name) {
        this.active = name;
        this.tabTargets.forEach((t) => {
            const on = t.dataset.tab === name;
            t.classList.toggle('ftab-active', on);
            t.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        let shown = false;
        this.panelTargets.forEach((p) => {
            p.hidden = p.dataset.tab !== name;
            shown ||= !p.hidden;
        });
        if (this.hasEmptyTarget) this.emptyTarget.hidden = shown;
        const tab = name ?? 'props';
        this.tabInputTargets.forEach((i) => { i.value = tab; });
        this.tabNameTargets.forEach((el) => { el.textContent = tab; });
        if (name) this._store(name);
        this.dispatch('change', { detail: { tab: name } });
    }

    _store(name) {
        try { sessionStorage.setItem(this.storageKeyValue, name); } catch { /* stockage indisponible */ }
    }

    _load() {
        try { return sessionStorage.getItem(this.storageKeyValue); } catch { return null; }
    }
}
