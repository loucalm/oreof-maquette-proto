import { Controller } from '@hotwired/stimulus';

/**
 * Colonne de l'éditeur de formulaires : ajoute sous un formulaire les onglets créés dans l'éditeur
 * mais encore vides (pas encore enregistrés, gardés en sessionStorage par form_tabs_controller),
 * pour qu'un onglet apparaisse dans la colonne dès sa création. Une fois enregistré (premier champ
 * ou séparateur ajouté), il vient du serveur comme les autres.
 */
export default class extends Controller {
    static values = { key: String, href: String, current: String };

    connect() {
        this.render();
        window.addEventListener('form-tabs:local', this.onLocal);
        document.addEventListener('turbo:morph', this.render);
    }

    disconnect() {
        window.removeEventListener('form-tabs:local', this.onLocal);
        document.removeEventListener('turbo:morph', this.render);
    }

    onLocal = (event) => {
        if (event.detail?.key === this.keyValue) this.render();
    };

    render = () => {
        this.element.querySelectorAll('[data-nav-local-tab]').forEach((a) => a.remove());
        const server = new Set([...this.element.querySelectorAll('[data-nav-tab]')].map((a) => a.dataset.navTab));
        this._load().filter((name) => !server.has(name)).forEach((name) => {
            const a = document.createElement('a');
            a.href = this.hrefValue.replace('__ONGLET__', encodeURIComponent(name));
            a.dataset.navLocalTab = name;
            a.className = 'dnav-tab dnav-tab-local';
            a.title = 'Onglet vide : il sera enregistré avec son premier champ ou séparateur';
            a.textContent = name;
            if (name === this.currentValue) {
                a.classList.add('dnav-tab-current');
                a.setAttribute('aria-current', 'page');
            }
            this.element.appendChild(a);
        });
        this.element.hidden = 0 === this.element.querySelectorAll('[data-nav-tab], [data-nav-local-tab]').length;
    };

    _load() {
        try {
            const names = JSON.parse(sessionStorage.getItem(this.keyValue) ?? '[]');

            return Array.isArray(names) ? names.filter((n) => typeof n === 'string' && n !== '') : [];
        } catch {
            return [];
        }
    }
}
