import { Controller } from '@hotwired/stimulus';

/**
 * Enregistrement automatique d'un formulaire : chaque changement validé (case, liste, ou champ
 * texte quitté / Entrée) envoie le formulaire, sans bouton « Enregistrer ».
 *
 * L'envoi passe par fetch, sans suivre la redirection : le message du serveur reste en session
 * et s'affiche au rafraîchissement de la page (morphing Turbo, défilement conservé). La
 * confirmation d'impact (contrôleur `impact`) s'applique comme pour un envoi classique, car
 * on déclenche un vrai événement `submit` avant d'envoyer.
 */
export default class extends Controller {
    connect() {
        this.element.addEventListener('change', this.onChange);
        this.element.addEventListener('submit', this.onSubmit);
    }

    disconnect() {
        this.element.removeEventListener('change', this.onChange);
        this.element.removeEventListener('submit', this.onSubmit);
    }

    onChange = (event) => {
        if (event.target.closest('[data-autosave-skip]')) return;
        if (!this.element.checkValidity()) {
            this.element.reportValidity();

            return;
        }
        this.element.requestSubmit();
    };

    onSubmit = async (event) => {
        if (event.defaultPrevented) return; // arrêté par la confirmation d'impact
        event.preventDefault();
        if (this.saving) return;
        this.saving = true;
        this.element.setAttribute('aria-busy', 'true');
        try {
            await fetch(this.element.action, {
                method: 'POST',
                body: new FormData(this.element),
                redirect: 'manual',
            });
        } catch (e) {
            console.error(e);
        }
        this.saving = false;
        this.element.removeAttribute('aria-busy');
        if (window.Turbo) window.Turbo.visit(window.location.href, { action: 'replace' });
        else window.location.reload();
    };
}
