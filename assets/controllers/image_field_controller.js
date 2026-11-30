import { Controller } from '@hotwired/stimulus';

/**
 * Champ « image » : le fichier choisi est téléversé aussitôt (POST image_upload),
 * l'URL renvoyée remplit l'input caché `…[src]`, puis un `change` est émis
 * pour que l'enregistrement en direct (autosave) prenne la nouvelle valeur.
 * Le `change` de l'input fichier lui-même est arrêté : il n'a rien à enregistrer.
 */
export default class extends Controller {
    static targets = ['src', 'preview', 'placeholder', 'remove', 'pickLabel', 'error'];

    static values = { url: String };

    async upload(event) {
        event.stopPropagation();
        const input = event.target;
        const file = input.files?.[0];
        if (!file) {
            return;
        }
        this._error('');
        this.pickLabelTarget.textContent = 'Envoi…';

        const body = new FormData();
        body.append('file', file);
        try {
            const res = await fetch(this.urlValue, { method: 'POST', body, headers: { Accept: 'application/json' } });
            if (!res.ok) {
                throw new Error(res.status === 422 ? 'Fichier refusé : PNG, JPEG, GIF ou WebP, 5 Mo max.' : 'Envoi impossible.');
            }
            const { src } = await res.json();
            this._set(src);
        } catch (e) {
            this._error(e.message);
            this._refreshLabel();
        } finally {
            input.value = '';
        }
    }

    remove() {
        this._set('');
    }

    _set(src) {
        this.srcTarget.value = src;
        this.previewTarget.src = src;
        this.previewTarget.classList.toggle('hidden', !src);
        this.placeholderTarget.classList.toggle('hidden', !!src);
        this.removeTarget.classList.toggle('hidden', !src);
        this._refreshLabel();
        this.srcTarget.dispatchEvent(new Event('change', { bubbles: true }));
    }

    _refreshLabel() {
        this.pickLabelTarget.textContent = this.srcTarget.value ? "Remplacer l'image" : 'Choisir une image';
    }

    _error(message) {
        this.errorTarget.textContent = message;
        this.errorTarget.classList.toggle('hidden', !message);
    }
}
